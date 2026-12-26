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

/*
 * Job Seekers: people looking for work (from the family survey, the talent pool sign-up or added here).
 * List with filters (status, education: exact / this and above / between, search), details and remarks,
 * add / edit, active–inactive, password reset link for the talent pool account, Excel export
 * (export_job_seekers.php, same filter parameters).
 * All actions answer with JSON; values go to the database as query parameters.
 */
$json = function (array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($d);
    exit;
};
$p = fn($k) => trim((string) ($_POST[$k] ?? ''));
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));

/* ------------------------------------------------------------ list (also used by the old page's parameters) */
if (($_POST['formType'] ?? '') === 'ajax_fetch') {
    $offset = max(0, (int) ($_POST['offset'] ?? 0));
    $limit = min(500, max(1, (int) ($_POST['limit'] ?? 20)));
    $status = $p('status_filter') ?: 'active';
    $edu = (int) $p('education_filter');
    $mode = $p('education_mode') ?: 'exact';
    $eduEnd = (int) $p('education_end');
    $search = $p('search_term');
    if (filter_var($_POST['search_mode'] ?? false, FILTER_VALIDATE_BOOLEAN)) { $status = 'all'; $edu = 0; }   // old "search mode": search everyone

    $w = [];
    $a = [];
    if ($status === 'active') $w[] = "js.status = 'Active'";
    elseif ($status === 'inactive') $w[] = "js.status = 'Inactive'";
    if ($edu) {
        $a[] = $edu;
        if ($mode === 'above') $w[] = "js.education IN (SELECT id FROM education_levels WHERE rank >= (SELECT rank FROM education_levels WHERE id = $" . count($a) . "))";
        elseif ($mode === 'range' && $eduEnd) {
            $a[] = $eduEnd;
            $w[] = "js.education IN (SELECT id FROM education_levels WHERE rank BETWEEN LEAST((SELECT rank FROM education_levels WHERE id = $" . (count($a) - 1) . "), (SELECT rank FROM education_levels WHERE id = $" . count($a) . "))
                    AND GREATEST((SELECT rank FROM education_levels WHERE id = $" . (count($a) - 1) . "), (SELECT rank FROM education_levels WHERE id = $" . count($a) . ")))";
        } else $w[] = "js.education = $" . count($a);
    }
    if ($search !== '') {
        $a[] = '%' . $search . '%';
        $n = '$' . count($a);
        $w[] = "(js.name ILIKE $n OR js.contact ILIKE $n OR js.skills ILIKE $n OR js.preferences ILIKE $n OR js.email ILIKE $n)";
    }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $cnt = pg_query_params($con, "SELECT COUNT(*) FROM job_seeker_data js $where", $a);
    $total = $cnt ? (int) pg_fetch_result($cnt, 0, 0) : 0;
    $a[] = $limit;
    $a[] = $offset;
    $r = pg_query_params($con, "SELECT js.id, js.name, js.dob, js.email, js.contact, js.education, js.skills, js.preferences, js.address1, js.status, js.remarks,
            js.created_at, js.updated_at, js.created_by, el.name AS education_name, s.parent_name, s.address, s.surveyor_id, m.fullname AS added_by_name
        FROM job_seeker_data js
        LEFT JOIN education_levels el ON js.education = el.id
        LEFT JOIN survey_data s ON js.family_id = s.family_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = COALESCE(s.surveyor_id, js.created_by)
        $where ORDER BY js.created_at DESC NULLS LAST, js.id DESC LIMIT $" . (count($a) - 1) . " OFFSET $" . count($a), $a);
    if (!$r) { error_log('job_seekers list: ' . pg_last_error($con)); $json(['success' => false, 'message' => 'Could not load the list.'], 500); }
    $rows = pg_fetch_all($r) ?: [];
    $json(['success' => true, 'records' => $rows, 'isLastBatch' => count($rows) < $limit, 'totalFiltered' => $total, 'currentOffset' => $offset, 'currentLimit' => $limit]);
}

/* ------------------------------------------------------------ password reset link for the talent pool account */
if (($_POST['formType'] ?? '') === 'generate_reset_link') {
    $id = (int) $p('id');
    $r = pg_query_params($con, "SELECT id, name, contact FROM job_seeker_data WHERE id = $1", [$id]);
    $s = $r ? pg_fetch_assoc($r) : null;
    if (!$s) $json(['success' => false, 'message' => 'Job seeker not found.']);
    $minutes = 60;
    $raw = bin2hex(random_bytes(32));
    pg_query_params($con, "UPDATE candidate_reset_tokens SET used_at = NOW() WHERE seeker_id = $1 AND used_at IS NULL", [$id]);   // only the newest link works
    $ok = pg_query_params($con, "INSERT INTO candidate_reset_tokens (seeker_id, token_hash, expires_at, created_by) VALUES ($1, $2, $3, $4)",
        [$id, password_hash($raw, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + $minutes * 60), $associatenumber]);
    if (!$ok) $json(['success' => false, 'message' => 'Could not create the link.']);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $json(['success' => true, 'link' => $scheme . '://' . $_SERVER['HTTP_HOST'] . '/job-api/candidate_reset_password.php?token=' . $raw,
        'name' => $s['name'], 'contact' => $s['contact'], 'validMinutes' => $minutes]);
}

/* ------------------------------------------------------------ add, edit, status, remark */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $id = (int) $p('id');
    switch ($_POST['action']) {
        case 'update_status':
            $st = $p('status') === 'Inactive' ? 'Inactive' : 'Active';
            $r = pg_query_params($con, "UPDATE job_seeker_data SET status = $1, updated_at = CURRENT_TIMESTAMP WHERE id = $2", [$st, $id]);
            $json($r && pg_affected_rows($r) ? ['success' => true, 'message' => 'Marked ' . strtolower($st) . '.', 'status' => $st] : ['success' => false, 'message' => 'Could not change the status.']);
        case 'add_remark':
            $text = $p('remark');
            if ($text === '') $json(['success' => false, 'message' => 'Write the remark first.']);
            $line = '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["\r\n", "\n", "\r"], ' ', $text) . ' — ' . $fullname . "\n";
            $r = pg_query_params($con, "UPDATE job_seeker_data SET remarks = COALESCE(remarks, '') || $1::text, updated_at = CURRENT_TIMESTAMP WHERE id = $2 RETURNING remarks", [$line, $id]);
            $json($r && pg_num_rows($r) ? ['success' => true, 'message' => 'Remark added.', 'remarks' => pg_fetch_result($r, 0, 0)] : ['success' => false, 'message' => 'Could not add the remark.']);
        case 'update_job_seeker':
        case 'add_job_seeker':
            $contact = preg_replace('/\D/', '', $p('contact'));
            $dob = $p('dob');
            $edu = (int) $p('education');
            if ($p('name') === '' || !preg_match('/^\d{10}$/', $contact) || !$validDate($dob) || !$edu) $json(['success' => false, 'message' => 'Name, date of birth, a 10-digit contact number and education are required.']);
            $age = (int) date_diff(date_create($dob), date_create('today'))->y;
            if ($age < 18 || $age > 65) $json(['success' => false, 'message' => 'The job seeker must be between 18 and 65 years old (now ' . $age . ').']);
            $vals = [$p('name'), $dob, $p('email') !== '' ? $p('email') : null, $contact, $edu, $p('skills') !== '' ? $p('skills') : null, $p('preferences') !== '' ? $p('preferences') : null, $p('address') !== '' ? $p('address') : null];
            if ($_POST['action'] === 'update_job_seeker') {
                $vals[] = $id;
                $r = pg_query_params($con, "UPDATE job_seeker_data SET name = $1, dob = $2, email = $3, contact = $4, education = $5, skills = $6, preferences = $7, address1 = $8,
                    updated_at = CURRENT_TIMESTAMP WHERE id = $9", $vals);
                $json($r && pg_affected_rows($r) ? ['success' => true, 'message' => 'Details saved.'] : ['success' => false, 'message' => 'Could not save the details.']);
            }
            $vals[] = $associatenumber;
            $r = pg_query_params($con, "INSERT INTO job_seeker_data (name, dob, email, contact, education, skills, preferences, address1, created_by, status, created_at)
                VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, 'Active', CURRENT_TIMESTAMP) RETURNING id", $vals);
            $json($r && pg_num_rows($r) ? ['success' => true, 'message' => 'Job seeker added.', 'id' => (int) pg_fetch_result($r, 0, 0)] : ['success' => false, 'message' => 'Could not add the job seeker.']);
    }
    $json(['success' => false, 'message' => 'Unknown action.'], 400);
}

/* ------------------------------------------------------------ page */
$educations = pg_fetch_all(pg_query($con, "SELECT id, name FROM education_levels ORDER BY rank NULLS LAST, id")) ?: [];
$st = pg_fetch_assoc(pg_query($con, "SELECT COUNT(*) FILTER (WHERE status = 'Active') AS active, COUNT(*) FILTER (WHERE status = 'Inactive') AS inactive,
    COUNT(*) FILTER (WHERE created_at >= date_trunc('month', CURRENT_DATE)) AS month, COUNT(*) FILTER (WHERE created_by = 'talent_pool') AS pool FROM job_seeker_data")) ?: [];
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .js-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .js-bar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
        .js-bar .form-select, .js-bar .form-control { width: auto; }
        .js-seg { display: inline-flex; background: #f3f5f8; border-radius: 9px; padding: 3px; }
        .js-seg button { border: 0; background: none; padding: 4px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #5f6368; }
        .js-seg button.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .js-table { margin: 0; font-size: .88rem; }
        .js-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; white-space: nowrap; }
        .js-table td { vertical-align: middle; }
        .js-table tr > :first-child { padding-left: 16px; }
        .js-table tbody tr { cursor: pointer; }
        .js-table tbody tr:hover td { background: #f8faff; }
        .js-sub { font-size: .77rem; color: var(--rm-sub); }
        .js-clip { max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .js-foot { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 16px; border-top: 1px solid var(--rm-line); flex-wrap: wrap; }
        .js-note { display: inline-flex; align-items: center; gap: 3px; font-size: .72rem; color: #5f6b7a; background: #f3f5f8; border-radius: 6px; padding: 1px 6px; }
        .oc-dl { display: grid; grid-template-columns: 120px 1fr; gap: 6px 12px; font-size: .88rem; margin: 0; }
        .oc-dl dt { color: var(--rm-sub); font-weight: 500; }
        .oc-dl dd { margin: 0; word-break: break-word; }
        .oc-sec { font-size: .76rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 600; margin: 18px 0 8px; }
        .rm-tl { list-style: none; padding: 0; margin: 0; border-left: 2px solid var(--rm-line); }
        .rm-tl li { position: relative; padding: 0 0 12px 14px; font-size: .87rem; }
        .rm-tl li::before { content: ''; position: absolute; left: -6px; top: 5px; width: 10px; height: 10px; border-radius: 50%; background: #c9d6f2; border: 2px solid #fff; }
        .rm-tl .t { font-size: .74rem; color: var(--rm-sub); }
        .js-modal .form-label { font-size: .84rem; font-weight: 600; margin-bottom: 3px; }
        .js-modal .form-label.req::after { content: ' *'; color: #c0392b; }
        #jsGuide li { margin-bottom: 4px; }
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
            <div id="jsToast"></div>
            <div class="rm-stats">
                <div class="rm-stat hl"><i class="bi bi-person-check"></i><div class="k">Active</div><div class="v"><?= (int) ($st['active'] ?? 0) ?></div><div class="n">Looking for work</div></div>
                <div class="rm-stat"><i class="bi bi-person-dash"></i><div class="k">Inactive</div><div class="v"><?= (int) ($st['inactive'] ?? 0) ?></div><div class="n">Placed or no longer looking</div></div>
                <div class="rm-stat"><i class="bi bi-calendar-plus"></i><div class="k">Added this month</div><div class="v"><?= (int) ($st['month'] ?? 0) ?></div><div class="n">From surveys, sign-ups and here</div></div>
                <div class="rm-stat"><i class="bi bi-globe2"></i><div class="k">Talent pool sign-ups</div><div class="v"><?= (int) ($st['pool'] ?? 0) ?></div><div class="n">Registered online themselves</div></div>
            </div>

            <div class="js-card">
                <div class="js-bar">
                    <span class="js-seg" id="fStatus">
                        <button type="button" data-v="active" class="on">Active</button><button type="button" data-v="inactive">Inactive</button><button type="button" data-v="all">All</button>
                    </span>
                    <select class="form-select form-select-sm" id="fEdu" aria-label="Education"><option value="">Any education</option><?php foreach ($educations as $e): ?><option value="<?= (int) $e['id'] ?>"><?= $h($e['name']) ?></option><?php endforeach; ?></select>
                    <select class="form-select form-select-sm" id="fMode" aria-label="Education match" hidden><option value="exact">Exactly this</option><option value="above">This and above</option><option value="range">Between this and…</option></select>
                    <select class="form-select form-select-sm" id="fEnd" aria-label="Up to education" hidden><option value="">Choose upper level</option><?php foreach ($educations as $e): ?><option value="<?= (int) $e['id'] ?>"><?= $h($e['name']) ?></option><?php endforeach; ?></select>
                    <input type="search" class="form-control form-control-sm" id="fSearch" placeholder="Search name, phone, email, skills" style="min-width:230px">
                    <button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#guideModal" title="How the filters work" aria-label="How the filters work"><i class="bi bi-question-circle"></i></button>
                    <div class="ms-auto d-flex gap-2">
                        <button type="button" class="btn btn-light btn-sm" id="exportBtn"><i class="bi bi-file-earmark-excel"></i> Export</button>
                        <button type="button" class="btn btn-primary btn-sm" id="addBtn"><i class="bi bi-person-plus"></i> Add job seeker</button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table js-table">
                        <thead><tr><th>Name</th><th>Contact</th><th>Education</th><th>Skills and preferences</th><th>Added</th><th>Status</th></tr></thead>
                        <tbody id="rows"></tbody>
                    </table>
                </div>
                <div class="rm-empty py-5" id="empty" hidden><i class="bi bi-search"></i><div>No job seekers match these filters.</div></div>
                <div class="js-foot">
                    <span class="js-sub" id="info">Loading…</span>
                    <div class="d-flex gap-2 align-items-center">
                        <select class="form-select form-select-sm" id="perLoad" style="width:auto" aria-label="Rows per load"><option>20</option><option>50</option><option>100</option><option>200</option></select>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="moreBtn" hidden>Load more</button>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- details -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="detail" style="width:min(520px,100%)">
        <div class="offcanvas-header border-bottom">
            <div><h5 class="offcanvas-title mb-0" id="dName"></h5><div class="js-sub" id="dSub"></div></div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
            <div class="d-flex gap-2 flex-wrap mb-3">
                <button type="button" class="btn btn-outline-primary btn-sm" id="dEdit"><i class="bi bi-pencil"></i> Edit</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="dStatus"></button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="dReset"><i class="bi bi-key"></i> Password reset link</button>
                <a class="btn btn-outline-success btn-sm" id="dCall"><i class="bi bi-telephone"></i> Call</a>
            </div>
            <dl class="oc-dl" id="dInfo"></dl>
            <div class="oc-sec">Remarks</div>
            <ul class="rm-tl" id="dRemarks"></ul>
            <div class="mt-2">
                <textarea class="form-control form-control-sm" id="dRemark" rows="2" maxlength="1000" placeholder="Add a remark, e.g. called, interview fixed, placed at…"></textarea>
                <button type="button" class="btn btn-primary btn-sm mt-2" id="dRemarkBtn"><i class="bi bi-chat-left-text"></i> Add remark</button>
            </div>
        </div>
    </div>

    <!-- add / edit -->
    <div class="modal fade js-modal" id="formModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <form class="modal-content" id="seekerForm" novalidate>
                <input type="hidden" name="action" id="fAction"><input type="hidden" name="id" id="fId">
                <div class="modal-header"><h5 class="modal-title" id="fTitle">Add job seeker</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body row g-3">
                    <div class="col-md-6"><label class="form-label req" for="mName">Name</label><input class="form-control" id="mName" name="name" maxlength="120" required></div>
                    <div class="col-md-3"><label class="form-label req" for="mDob">Date of birth</label><input type="date" class="form-control" id="mDob" name="dob" max="<?= date('Y-m-d') ?>" required><div class="js-sub mt-1" id="mAge">Age: –</div></div>
                    <div class="col-md-3"><label class="form-label req" for="mContact">Contact</label><input type="tel" class="form-control" id="mContact" name="contact" inputmode="numeric" maxlength="10" pattern="[0-9]{10}" placeholder="10 digits" required></div>
                    <div class="col-md-6"><label class="form-label" for="mEmail">Email</label><input type="email" class="form-control" id="mEmail" name="email" maxlength="120"></div>
                    <div class="col-md-6"><label class="form-label req" for="mEdu">Education</label><select class="form-select" id="mEdu" name="education" required><option value="">Choose</option><?php foreach ($educations as $e): ?><option value="<?= (int) $e['id'] ?>"><?= $h($e['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-6"><label class="form-label" for="mSkills">Skills and experience</label><input class="form-control" id="mSkills" name="skills" maxlength="300" placeholder="e.g. computer, driving, tailoring"></div>
                    <div class="col-md-6"><label class="form-label" for="mPref">Job preferences</label><input class="form-control" id="mPref" name="preferences" maxlength="500" placeholder="e.g. full-time, nearby, retail"></div>
                    <div class="col-12"><label class="form-label" for="mAddr">Address</label><textarea class="form-control" id="mAddr" name="address" rows="2" maxlength="500"></textarea></div>
                    <div class="col-12 js-sub">Job seekers must be between 18 and 65 years old.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="fSave">Save</button></div>
            </form>
        </div>
    </div>

    <!-- reset link -->
    <div class="modal fade" id="resetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title"><i class="bi bi-key"></i> Password reset link</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <p class="mb-2">For <b id="rName"></b> (<span id="rContact"></span>), to set a new password for their talent pool account.</p>
                    <div class="input-group mb-2"><input class="form-control" id="rLink" readonly><button class="btn btn-outline-secondary" type="button" id="rCopy"><i class="bi bi-clipboard"></i> Copy</button></div>
                    <div class="js-sub">Works once, for <span id="rMin"></span> minutes. Making a new link cancels older ones.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><a class="btn btn-success" id="rWa" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Send on WhatsApp</a></div>
            </div>
        </div>
    </div>

    <!-- guide -->
    <div class="modal fade" id="guideModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title"><i class="bi bi-funnel"></i> How the filters work</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body small" id="jsGuide">
                    <p><b>Status</b>: Active (default) are still looking for work; Inactive are placed or no longer looking; All shows both.</p>
                    <p><b>Education</b>: pick a level, then how to match it:</p>
                    <ul>
                        <li><b>Exactly this</b>: only that level (Graduate shows Graduates only).</li>
                        <li><b>This and above</b>: that level or higher (12th Pass shows 12th, ITI, Diploma, Graduate, PG).</li>
                        <li><b>Between this and…</b>: a band; choose the upper level too (10th to Graduate).</li>
                    </ul>
                    <p><b>Search</b> looks at name, phone, email, skills and preferences, within the status and education you chose. To find anyone, choose <b>All</b> and no education.</p>
                    <ul>
                        <li>The filters are kept in the page address, so copying the address shares the same view.</li>
                        <li><b>Export</b> downloads everyone who matches the filters, not just the rows on screen.</li>
                        <li>People who signed up online themselves show “talent pool” as who added them.</li>
                    </ul>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Got it</button></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (() => {
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const ageOf = d => { if (!d) return null; const b = new Date(d), t = new Date(); if (isNaN(b)) return null; let a = t.getFullYear() - b.getFullYear(); const m = t.getMonth() - b.getMonth(); if (m < 0 || (m === 0 && t.getDate() < b.getDate())) a--; return a; };
            const fmtD = d => d ? new Date(String(d).replace(' ', 'T')).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '';
            const post = data => fetch('job_seekers.php', { method: 'POST', body: data instanceof FormData ? data : new URLSearchParams(data) }).then(r => r.json());
            const toast = (msg, ok = true) => { $('jsToast').innerHTML = `<div class="alert alert-${ok ? 'success' : 'danger'} alert-dismissible fade show py-2"><i class="bi ${ok ? 'bi-check2-circle' : 'bi-exclamation-triangle'}"></i> ${esc(msg)}<button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>`; };

            /* ---------- filters (kept in the address; old links with search_mode still work) */
            const f = { status: 'active', education: '', mode: 'exact', end: '', search: '' };
            const u = new URLSearchParams(location.search);
            if (u.get('search_mode') === '1') { f.status = 'all'; f.search = u.get('search') || ''; }
            else { f.status = ['active', 'inactive', 'all'].includes(u.get('status')) ? u.get('status') : 'active'; f.education = u.get('education') || ''; f.mode = u.get('education_mode') || 'exact'; f.end = u.get('education_end') || ''; f.search = u.get('search') || ''; }
            const syncUi = () => {
                document.querySelectorAll('#fStatus button').forEach(b => b.classList.toggle('on', b.dataset.v === f.status));
                $('fEdu').value = f.education; $('fMode').value = f.mode; $('fEnd').value = f.end; $('fSearch').value = f.search;
                $('fMode').hidden = !f.education; $('fEnd').hidden = !(f.education && f.mode === 'range');
            };
            const syncUrl = () => {
                const q = new URLSearchParams();
                if (f.status !== 'active') q.set('status', f.status);
                if (f.education) { q.set('education', f.education); if (f.mode !== 'exact') q.set('education_mode', f.mode); if (f.mode === 'range' && f.end) q.set('education_end', f.end); }
                if (f.search) q.set('search', f.search);
                history.replaceState({}, '', 'job_seekers.php' + (q.toString() ? '?' + q : ''));
            };
            $('fStatus').addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; f.status = b.dataset.v; reload(); });
            $('fEdu').addEventListener('change', () => { f.education = $('fEdu').value; reload(); });
            $('fMode').addEventListener('change', () => { f.mode = $('fMode').value; if (f.mode !== 'range' || f.end) reload(); else syncUi(); });
            $('fEnd').addEventListener('change', () => { f.end = $('fEnd').value; reload(); });
            let tSearch;
            $('fSearch').addEventListener('input', () => { clearTimeout(tSearch); tSearch = setTimeout(() => { f.search = $('fSearch').value.trim(); reload(); }, 350); });
            $('perLoad').addEventListener('change', () => reload());

            /* ---------- list */
            let rows = [], offset = 0, total = 0, last = true, busy = false;
            const byId = id => rows.find(r => String(r.id) === String(id));
            function render() {
                $('rows').innerHTML = rows.map(r => {
                    const a = ageOf(r.dob), nRem = (r.remarks || '').trim() ? (r.remarks || '').trim().split('\n').length : 0;
                    return `<tr data-id="${r.id}">
                        <td><b>${esc(r.name)}</b>${nRem ? ` <span class="js-note" title="${nRem} remark${nRem === 1 ? '' : 's'}"><i class="bi bi-chat-left-text"></i>${nRem}</span>` : ''}<div class="js-sub">#${r.id}${a !== null ? ' · ' + a + ' yrs' : ''}</div></td>
                        <td class="text-nowrap">${esc(r.contact)}<div class="js-sub">${esc(r.email || '')}</div></td>
                        <td>${esc(r.education_name || '–')}</td>
                        <td><div class="js-clip">${esc(r.skills || '–')}</div><div class="js-sub js-clip">${esc(r.preferences || '')}</div></td>
                        <td class="text-nowrap">${esc(fmtD(r.created_at))}<div class="js-sub">${esc(r.created_by === 'talent_pool' && !r.surveyor_id ? 'talent pool' : (r.added_by_name || r.surveyor_id || r.created_by || ''))}${r.surveyor_id ? ' · survey' : ''}</div></td>
                        <td><span class="rm-pill ${r.status === 'Active' ? 'ok' : 'muted'}">${esc(r.status || '–')}</span></td>
                    </tr>`;
                }).join('');
                $('empty').hidden = rows.length > 0;
                $('info').textContent = total ? `Showing ${rows.length} of ${total}` : 'No job seekers match';
                $('moreBtn').hidden = last;
            }
            function load(reset) {
                if (busy) return; busy = true;
                if (reset) { rows = []; offset = 0; }
                $('moreBtn').disabled = true; $('info').textContent = 'Loading…';
                post({ formType: 'ajax_fetch', offset, limit: $('perLoad').value, status_filter: f.status, education_filter: f.education, education_mode: f.mode, education_end: f.end, search_term: f.search })
                    .then(d => { if (!d.success) throw new Error(d.message); rows = rows.concat(d.records); offset = rows.length; total = d.totalFiltered; last = d.isLastBatch; render(); })
                    .catch(e => { $('info').textContent = 'Could not load the list. ' + (e.message || ''); })
                    .finally(() => { busy = false; $('moreBtn').disabled = false; });
            }
            function reload() { syncUi(); syncUrl(); load(true); }
            $('moreBtn').addEventListener('click', () => load(false));
            $('exportBtn').addEventListener('click', () => {
                const q = new URLSearchParams({ status: f.status, education: f.education, education_mode: f.mode, education_end: f.end, search: f.search });
                location.href = 'export_job_seekers.php?' + q;
            });

            /* ---------- details panel */
            const oc = new bootstrap.Offcanvas($('detail'));
            let cur = null;
            function showRemarks(text) {
                const lines = String(text || '').split('\n').map(s => s.trim()).filter(Boolean).reverse();
                $('dRemarks').innerHTML = lines.length ? lines.map(l => { const m = l.match(/^\[([^\]]+)\]\s*(.*)$/); return `<li><div class="t">${esc(m ? m[1] : '')}</div>${esc(m ? m[2] : l)}</li>`; }).join('')
                    : '<li class="js-sub" style="list-style:none">No remarks yet.</li>';
            }
            function openDetail(id) {
                cur = byId(id); if (!cur) return;
                const a = ageOf(cur.dob);
                $('dName').textContent = cur.name;
                $('dSub').textContent = '#' + cur.id + ' · ' + (cur.status || '') + (cur.created_at ? ' · added ' + fmtD(cur.created_at) : '');
                $('dStatus').innerHTML = cur.status === 'Active' ? '<i class="bi bi-pause-circle"></i> Mark inactive' : '<i class="bi bi-play-circle"></i> Mark active';
                $('dCall').href = 'tel:' + cur.contact;
                const row = (k, v) => v ? `<dt>${k}</dt><dd>${esc(v)}</dd>` : '';
                $('dInfo').innerHTML = row('Date of birth', cur.dob ? fmtD(cur.dob) + (a !== null ? ' (' + a + ' years)' : '') : '') + row('Contact', cur.contact) + row('Email', cur.email)
                    + row('Education', cur.education_name) + row('Skills', cur.skills) + row('Preferences', cur.preferences) + row('Address', cur.address || cur.address1)
                    + row('Family', cur.parent_name ? cur.parent_name + ' (survey)' : '') + row('Added by', cur.created_by === 'talent_pool' && !cur.surveyor_id ? 'Talent pool sign-up' : (cur.added_by_name || cur.surveyor_id || cur.created_by))
                    + row('Last change', cur.updated_at ? fmtD(cur.updated_at) : '');
                showRemarks(cur.remarks); $('dRemark').value = '';
                oc.show();
            }
            $('rows').addEventListener('click', e => { const tr = e.target.closest('tr[data-id]'); if (tr) openDetail(tr.dataset.id); });
            $('dStatus').addEventListener('click', () => {
                const to = cur.status === 'Active' ? 'Inactive' : 'Active';
                post({ action: 'update_status', id: cur.id, status: to }).then(d => { toast(d.message, d.success); if (d.success) { cur.status = d.status; render(); openDetail(cur.id); } });
            });
            $('dRemarkBtn').addEventListener('click', () => {
                const t = $('dRemark').value.trim(); if (!t) return $('dRemark').focus();
                const b = $('dRemarkBtn'); b.disabled = true;
                post({ action: 'add_remark', id: cur.id, remark: t }).then(d => { if (d.success) { cur.remarks = d.remarks; showRemarks(d.remarks); $('dRemark').value = ''; render(); } else toast(d.message, false); }).finally(() => b.disabled = false);
            });
            $('dReset').addEventListener('click', () => {
                if (!confirm('Make a password reset link for ' + cur.name + '?')) return;
                post({ formType: 'generate_reset_link', id: cur.id }).then(d => {
                    if (!d.success) return toast(d.message, false);
                    $('rName').textContent = d.name; $('rContact').textContent = d.contact; $('rLink').value = d.link; $('rMin').textContent = d.validMinutes;
                    let ph = String(d.contact || '').replace(/\D/g, ''); if (ph.length === 10) ph = '91' + ph;
                    const msg = `Hello ${d.name},\n\nUse this link to set a new password for your RSSI Talent Pool account:\n${d.link}\n\nThe link works once, for ${d.validMinutes} minutes.`;
                    $('rWa').href = 'https://wa.me/' + ph + '?text=' + encodeURIComponent(msg);
                    $('rCopy').innerHTML = '<i class="bi bi-clipboard"></i> Copy';
                    bootstrap.Modal.getOrCreateInstance($('resetModal')).show();
                });
            });
            $('rCopy').addEventListener('click', () => { navigator.clipboard.writeText($('rLink').value).then(() => $('rCopy').innerHTML = '<i class="bi bi-check2"></i> Copied'); });

            /* ---------- add / edit */
            const fm = bootstrap.Modal.getOrCreateInstance($('formModal'));
            const ageHint = () => { const a = ageOf($('mDob').value); $('mAge').textContent = a === null ? 'Age: –' : 'Age: ' + a + (a < 18 ? ' (must be at least 18)' : a > 65 ? ' (must be 65 or under)' : ''); $('mAge').classList.toggle('text-danger', a !== null && (a < 18 || a > 65)); };
            $('mDob').addEventListener('change', ageHint);
            $('mContact').addEventListener('input', e => e.target.value = e.target.value.replace(/\D/g, '').slice(0, 10));
            function openForm(r) {
                $('seekerForm').reset();
                $('fAction').value = r ? 'update_job_seeker' : 'add_job_seeker'; $('fId').value = r ? r.id : '';
                $('fTitle').textContent = r ? 'Edit ' + r.name : 'Add job seeker';
                if (r) { $('mName').value = r.name || ''; $('mDob').value = (r.dob || '').slice(0, 10); $('mContact').value = r.contact || ''; $('mEmail').value = r.email || ''; $('mEdu').value = r.education || ''; $('mSkills').value = r.skills || ''; $('mPref').value = r.preferences || ''; $('mAddr').value = r.address1 || ''; }
                ageHint(); fm.show();
            }
            $('addBtn').addEventListener('click', () => openForm(null));
            $('dEdit').addEventListener('click', () => { oc.hide(); openForm(cur); });
            $('seekerForm').addEventListener('submit', e => {
                e.preventDefault();
                const form = e.target;
                if (!form.checkValidity()) { const bad = form.querySelector(':invalid'); bad.focus(); bad.reportValidity(); return; }
                const a = ageOf($('mDob').value); if (a < 18 || a > 65) { $('mDob').focus(); return alert('The job seeker must be between 18 and 65 years old.'); }
                const b = $('fSave'); b.disabled = true;
                post(new FormData(form)).then(d => { toast(d.message, d.success); if (d.success) { fm.hide(); load(true); } }).catch(() => toast('Could not save. Please try again.', false)).finally(() => b.disabled = false);
            });

            syncUi(); load(true);
        })();
    </script>
</body>

</html>
