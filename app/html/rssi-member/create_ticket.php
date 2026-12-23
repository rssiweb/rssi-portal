<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/drive.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$TICKET_TYPES = [
    'support_ticket' => ['Support ticket', 'bi-life-preserver', '#0052cc', 'Ask for help or report a problem.'],
    'incident'       => ['Incident', 'bi-exclamation-octagon', '#de350b', 'Report something that happened and needs attention.'],
    'memo'           => ['Memo', 'bi-file-earmark-text', '#6554c0', 'Share a formal note or instruction.'],
    'escalation'     => ['Escalation', 'bi-arrow-up-right-circle', '#ff8b00', 'Take an unresolved issue to the next level.'],
];
$SEVERITIES = ['Low' => '#00875a', 'Medium' => '#ff8b00', 'High' => '#de350b', 'Critical' => '#bf2600'];

$cmdtuples = null;
$error = '';
$ticket_id = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action_selection = (string)($_POST['action_selection'] ?? '');
    $severity = (string)($_POST['severity'] ?? '');
    $short_raw = trim((string)($_POST['short_description'] ?? ''));
    $long_raw = trim((string)($_POST['long_description'] ?? ''));

    if (!isset($TICKET_TYPES[$action_selection])) $error = 'Please choose what kind of ticket this is.';
    elseif ($short_raw === '') $error = 'Please add a short summary.';
    elseif ($long_raw === '') $error = 'Please describe the issue.';
    elseif (!isset($SEVERITIES[$severity])) $error = 'Please choose a priority.';

    if ($error === '') {
        $ticket_id = uniqid();
        // stored HTML-escaped, as before (other pages and emails expect this)
        $short_description = htmlspecialchars($short_raw, ENT_QUOTES, 'UTF-8');
        $long_description = htmlspecialchars($long_raw, ENT_QUOTES, 'UTF-8');
        $raised_for = json_encode(array_values(array_filter((array)($_POST['associates'] ?? []), 'strlen')));
        $category = json_encode(array_values(array_filter((array)($_POST['category'] ?? []), 'strlen')));
        $timestamp = date('Y-m-d H:i:s');

        $doclink = null;
        if (!empty($_FILES['upload_file']['name'])) {
            $upload_file = $_FILES['upload_file'];
            $filename = $ticket_id . "_" . time();
            $parent = '19j8P2pM1kSy3Dc_Clr-GcQlYCl5ZMAiQ';
            $doclink = uploadeToDrive($upload_file, $parent, $filename);
        }

        $result = pg_query_params($con, "INSERT INTO support_ticket (ticket_id, short_description, long_description, upload_file, severity, raised_by, raised_for, timestamp, action, category)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)",
            [$ticket_id, $short_description, $long_description, $doclink, $severity, $associatenumber, $raised_for, $timestamp, $action_selection, $category]);
        $cmdtuples = $result ? pg_affected_rows($result) : 0;
        if ($cmdtuples == 1) {
            pg_query_params($con, "INSERT INTO support_ticket_status (ticket_id, status, updated_by) VALUES ($1, 'Open', $2)", [$ticket_id, $associatenumber]);
            if (($email ?? "") != "") {
                sendEmail("ticketcreate", array(
                    "ticket_id" => $ticket_id,
                    "short_description" => $short_description,
                    "severity" => $severity,
                    "category" => $category,
                    "ticket_raisedby_name" => $fullname,
                    "ticket_raisedby_id" => $associatenumber,
                    "timestamp" => @date("d/m/Y g:i a", strtotime($timestamp))
                ), $email);
            }
        } else {
            $error = 'The ticket could not be created. Please try again.';
        }
    }
}

// Your latest tickets (side panel)
$recent = [];
$rr = pg_query_params($con, "SELECT t.ticket_id, t.short_description, t.timestamp, COALESCE(s.status, 'Open') AS status
    FROM support_ticket t
    LEFT JOIN LATERAL (SELECT status FROM support_ticket_status x WHERE x.ticket_id = t.ticket_id ORDER BY x.timestamp DESC LIMIT 1) s ON true
    WHERE t.raised_by = $1 ORDER BY t.timestamp DESC LIMIT 5", [$associatenumber]);
if ($rr) $recent = pg_fetch_all($rr) ?: [];

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$old = fn($k) => ($error !== '' ? (string)($_POST[$k] ?? '') : '');
$statusClass = ['Open' => 'new', 'In Progress' => 'prog', 'Resolved' => 'res', 'Closed' => 'cl'];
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

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <!-- Include jQuery -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <!-- Include Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

    <style>
        :root { --tk-blue: #0052cc; --tk-text: #172b4d; --tk-sub: #5e6c84; --tk-line: #ebecf0; --tk-border: #dfe1e6; }
        .ct { color: var(--tk-text); }
        .ct-card { background: #fff; border-radius: 12px; box-shadow: 0 1px 2px rgba(9, 30, 66, .12); }
        .ct-main { padding: 22px 26px; }
        .ct-main h2 { font-size: 20px; font-weight: 600; margin: 0 0 4px; }
        .ct-lead { color: var(--tk-sub); font-size: 13.5px; margin-bottom: 18px; }
        .ct-label { font-size: 13px; font-weight: 600; color: #42526e; margin-bottom: 6px; display: block; }
        .ct-label .req { color: #de350b; }
        .ct-types { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
        @media (max-width: 767px) { .ct-types { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .ct-type input { position: absolute; opacity: 0; pointer-events: none; }
        .ct-type label { display: block; height: 100%; border: 2px solid var(--tk-border); border-radius: 10px; padding: 12px; cursor: pointer; transition: all .15s; }
        .ct-type label:hover { border-color: #b3bac5; background: #fafbfc; }
        .ct-type input:checked + label { border-color: var(--tk-blue); background: #f0f6ff; box-shadow: 0 0 0 3px #deebff; }
        .ct-type input:focus-visible + label { outline: 2px solid #4c9aff; }
        .ct-type .ic { width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; color: #fff; font-size: 16px; margin-bottom: 8px; }
        .ct-type .t { font-weight: 600; font-size: 14px; }
        .ct-type .d { font-size: 12px; color: var(--tk-sub); line-height: 1.35; margin-top: 2px; }
        .ct-field { margin-top: 18px; }
        .ct-field .form-control, .ct-field .form-select { border-radius: 8px; }
        .ct-count { font-size: 11.5px; color: #7a869a; text-align: right; margin-top: 3px; }
        .ct-pri { display: flex; gap: 8px; flex-wrap: wrap; }
        .ct-pri input { position: absolute; opacity: 0; pointer-events: none; }
        .ct-pri label { border: 1px solid var(--tk-border); border-radius: 999px; padding: 6px 14px; font-size: 13px; font-weight: 600; cursor: pointer; color: #42526e; display: inline-flex; gap: 6px; align-items: center; transition: all .15s; }
        .ct-pri label:hover { background: #f4f5f7; }
        .ct-pri input:checked + label { color: #fff; border-color: transparent; }
        .ct-drop { display: block; border: 2px dashed var(--tk-border); border-radius: 10px; padding: 18px; text-align: center; color: var(--tk-sub); cursor: pointer; transition: all .15s; font-size: 13.5px; }
        .ct-drop:hover, .ct-drop.over { border-color: #4c9aff; background: #f0f6ff; color: var(--tk-blue); }
        .ct-drop i { font-size: 24px; display: block; margin-bottom: 4px; }
        .ct-drop .name { color: var(--tk-text); font-weight: 600; }
        .ct-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 22px; padding-top: 16px; border-top: 1px solid var(--tk-line); }
        .ct-side { padding: 18px 20px; }
        .ct-side h4 { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--tk-sub); font-weight: 700; margin: 0 0 12px; }
        .ct-steps { list-style: none; padding: 0; margin: 0; }
        .ct-steps li { display: flex; gap: 10px; margin-bottom: 12px; font-size: 13px; line-height: 1.45; }
        .ct-steps .n { width: 22px; height: 22px; border-radius: 50%; background: #deebff; color: var(--tk-blue); font-weight: 700; font-size: 12px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .ct-recent a { display: flex; justify-content: space-between; gap: 10px; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--tk-line); text-decoration: none; color: var(--tk-text); font-size: 13px; }
        .ct-recent a:last-child { border-bottom: 0; }
        .ct-recent a:hover .s { color: var(--tk-blue); }
        .ct-recent .s { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ct-recent .k { font-size: 11.5px; color: #7a869a; }
        .tk-loz { display: inline-block; font-size: 10.5px; font-weight: 700; text-transform: uppercase; border-radius: 3px; padding: 1px 6px; white-space: nowrap; }
        .tk-loz.new { background: #dfe1e6; color: #42526e; } .tk-loz.prog { background: #deebff; color: #0747a6; }
        .tk-loz.res { background: #e3fcef; color: #006644; } .tk-loz.cl { background: #dfe1e6; color: #42526e; }
        .ct-done { padding: 26px; text-align: center; }
        .ct-done .big { width: 56px; height: 56px; border-radius: 50%; background: #e3fcef; color: #00875a; font-size: 28px; display: inline-flex; align-items: center; justify-content: center; }
        .ct-done .id { font-family: monospace; background: #f4f5f7; border-radius: 6px; padding: 2px 8px; }
        .select2-container .select2-selection--multiple { min-height: 38px; border-color: #ced4da; border-radius: 8px; }
        .select2-container { width: 100% !important; }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle d-flex flex-wrap align-items-center gap-3">
            <div>
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <a href="ticket_log.php" class="ms-auto small fw-semibold text-decoration-none"><i class="bi bi-list-ul"></i> All tickets</a>
        </div><!-- End Page Title -->

        <section class="section ct">
            <div class="row g-4">
                <div class="col-lg-8">
                    <?php if ($cmdtuples == 1): ?>
                        <div class="ct-card ct-done mb-4">
                            <div class="big"><i class="bi bi-check2"></i></div>
                            <h2 class="mt-3 mb-1" style="font-size:20px;font-weight:600">Ticket created</h2>
                            <div class="text-muted">Your ticket ID is <span class="id"><?= $h($ticket_id) ?></span>. A confirmation has been emailed to you.</div>
                            <div class="d-flex gap-2 justify-content-center mt-3">
                                <a href="ticket-dashboard.php?ticket_id=<?= urlencode($ticket_id) ?>" class="btn btn-primary"><i class="bi bi-box-arrow-up-right"></i> Open ticket</a>
                                <a href="create_ticket.php" class="btn btn-light border"><i class="bi bi-plus-lg"></i> Create another</a>
                            </div>
                        </div>
                        <script>
                            if (window.history.replaceState) window.history.replaceState(null, null, window.location.href);
                        </script>
                    <?php else: ?>
                        <form method="POST" enctype="multipart/form-data" class="ct-card ct-main" id="ct-form" novalidate>
                            <h2>Create a ticket</h2>
                            <div class="ct-lead">Tell us what you need. Fields marked <span class="text-danger">*</span> are required.</div>

                            <?php if ($error !== ''): ?>
                                <div class="alert alert-danger py-2"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?></div>
                            <?php endif; ?>

                            <span class="ct-label">Ticket type <span class="req">*</span></span>
                            <div class="ct-types">
                                <?php foreach ($TICKET_TYPES as $key => [$label, $icon, $color, $desc]): ?>
                                    <div class="ct-type">
                                        <input type="radio" name="action_selection" id="type_<?= $key ?>" value="<?= $key ?>" <?= $old('action_selection') === $key ? 'checked' : '' ?> required>
                                        <label for="type_<?= $key ?>">
                                            <span class="ic" style="background:<?= $color ?>"><i class="bi <?= $icon ?>"></i></span>
                                            <div class="t"><?= $h($label) ?></div>
                                            <div class="d"><?= $h($desc) ?></div>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="ct-field">
                                <label class="ct-label" for="short_description">Summary <span class="req">*</span></label>
                                <input type="text" class="form-control" id="short_description" name="short_description" maxlength="150" required placeholder="A short title, e.g. Salary for November not credited" value="<?= $h($old('short_description')) ?>">
                                <div class="ct-count"><span id="sumCount">0</span>/150</div>
                            </div>

                            <div class="ct-field">
                                <label class="ct-label" for="long_description">Description <span class="req">*</span></label>
                                <textarea class="form-control" id="long_description" name="long_description" rows="5" required placeholder="What happened, when, and what you expected. Add anything that helps us act quickly."><?= $h($old('long_description')) ?></textarea>
                            </div>

                            <div class="row">
                                <div class="col-md-6 ct-field">
                                    <span class="ct-label">Priority <span class="req">*</span></span>
                                    <div class="ct-pri">
                                        <?php foreach ($SEVERITIES as $sev => $color): ?>
                                            <input type="radio" name="severity" id="sev_<?= $sev ?>" value="<?= $sev ?>" <?= $old('severity') === $sev ? 'checked' : '' ?> required data-color="<?= $color ?>">
                                            <label for="sev_<?= $sev ?>"><i class="bi bi-flag-fill" style="color:<?= $color ?>"></i> <?= $sev ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="col-md-6 ct-field">
                                    <label class="ct-label" for="category">Category</label>
                                    <select id="category" name="category[]" class="form-control" multiple="multiple" disabled></select>
                                    <div class="d-none mt-1 small text-muted" id="categoryLoading"><span class="spinner-border spinner-border-sm me-1"></span> Loading categories...</div>
                                    <div class="form-text" id="categoryHelp">Choose a ticket type first.</div>
                                </div>
                            </div>

                            <div class="ct-field" id="associates_container" style="display:none">
                                <label class="ct-label" for="associates">Concerned people</label>
                                <select id="associates" name="associates[]" class="form-control" multiple="multiple"></select>
                                <div class="form-text">The associates or students this ticket is about.</div>
                            </div>

                            <div class="ct-field">
                                <span class="ct-label">Attachment</span>
                                <label class="ct-drop" id="ct-drop" for="upload_file">
                                    <i class="bi bi-cloud-arrow-up"></i>
                                    <span id="ct-drop-text">Drop a file here or <u>browse</u> &middot; JPG, PNG or PDF</span>
                                </label>
                                <input class="d-none" type="file" id="upload_file" name="upload_file" accept=".jpg,.jpeg,.png,.pdf">
                            </div>

                            <div class="ct-actions">
                                <a href="ticket_log.php" class="btn btn-light border">Cancel</a>
                                <button type="submit" class="btn btn-primary" id="ct-submit"><i class="bi bi-send"></i> Create ticket</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>

                <div class="col-lg-4">
                    <div class="ct-card ct-side mb-4">
                        <h4>What happens next</h4>
                        <ol class="ct-steps">
                            <li><span class="n">1</span><span>You get a ticket ID and a confirmation email.</span></li>
                            <li><span class="n">2</span><span>The ticket is assigned to the right person, who moves it to <b>In progress</b>.</span></li>
                            <li><span class="n">3</span><span>Follow the conversation and reply on the ticket page. You are emailed when someone comments.</span></li>
                            <li><span class="n">4</span><span>Once it is sorted, it is marked <b>Resolved</b> or <b>Closed</b>.</span></li>
                        </ol>
                    </div>
                    <div class="ct-card ct-side ct-recent">
                        <h4>Your recent tickets</h4>
                        <?php if ($recent): foreach ($recent as $r): $st = $r['status'] ?: 'Open'; ?>
                                <a href="ticket-dashboard.php?ticket_id=<?= urlencode($r['ticket_id']) ?>">
                                    <span style="min-width:0"><span class="s d-block"><?= $h(html_entity_decode((string)$r['short_description'], ENT_QUOTES, 'UTF-8')) ?></span>
                                        <span class="k"><?= $h($r['ticket_id']) ?> &middot; <?= $h(date('d M Y', strtotime($r['timestamp']))) ?></span></span>
                                    <span class="tk-loz <?= $statusClass[$st] ?? 'new' ?>"><?= $h($st) ?></span>
                                </a>
                            <?php endforeach;
                        else: ?>
                            <div class="text-muted small">You have not raised any tickets yet.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/text-refiner.js?v=1.2.0"></script>

    <script>
        $(document).ready(function() {
            const form = document.getElementById('ct-form');
            if (!form) return;
            const oldCategories = <?= json_encode($error !== '' ? array_values((array)($_POST['category'] ?? [])) : []) ?>;

            $('#category').select2({ placeholder: 'Choose a ticket type first', allowClear: true, disabled: true });
            $('#associates').select2({
                ajax: {
                    url: 'search_beneficiaries.php',
                    dataType: 'json',
                    delay: 250,
                    data: params => ({ q: params.term, isActiveOnly: true }),
                    processResults: data => ({ results: data.results }),
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Search associates or students',
                allowClear: true
            });

            // Priority pills take the colour of their flag
            function paintPriority() {
                document.querySelectorAll('.ct-pri input').forEach(function(r) {
                    const l = document.querySelector('label[for="' + r.id + '"]');
                    l.style.background = r.checked ? r.dataset.color : '';
                    l.querySelector('i').style.color = r.checked ? '#fff' : r.dataset.color;
                });
            }
            document.querySelectorAll('.ct-pri input').forEach(r => r.addEventListener('change', paintPriority));
            paintPriority();

            // Summary counter
            const sum = document.getElementById('short_description'), cnt = document.getElementById('sumCount');
            const count = () => cnt.textContent = sum.value.length;
            sum.addEventListener('input', count);
            count();

            // Categories for the chosen ticket type; concerned people for every type except support tickets
            function loadCategories(action) {
                const $cat = $('#category');
                $cat.empty().prop('disabled', true).trigger('change');
                document.getElementById('associates_container').style.display = action && action !== 'support_ticket' ? '' : 'none';
                if (!action) return;
                $('#categoryLoading').removeClass('d-none');
                $('#categoryHelp').text('');
                $.ajax({
                    url: 'get_categories_create_ticket.php',
                    data: { action: action },
                    dataType: 'json',
                    timeout: 10000,
                    success: function(categories) {
                        if (categories && categories.length) {
                            categories.forEach(c => $cat.append($('<option>', { value: c, text: c })));
                            $cat.prop('disabled', false);
                            if (oldCategories.length) $cat.val(oldCategories);
                            $('#categoryHelp').text('You can pick more than one.');
                        } else {
                            $('#categoryHelp').text('No categories for this type.');
                        }
                        $cat.select2({ placeholder: 'Select categories', allowClear: true });
                    },
                    error: function() { $('#categoryHelp').text('Could not load categories. Please try again.'); },
                    complete: function() { $('#categoryLoading').addClass('d-none'); }
                });
            }
            document.querySelectorAll('input[name="action_selection"]').forEach(r => r.addEventListener('change', () => loadCategories(r.value)));
            const chosen = document.querySelector('input[name="action_selection"]:checked');
            if (chosen) loadCategories(chosen.value);

            // Attachment: click or drag and drop
            const drop = document.getElementById('ct-drop'), file = document.getElementById('upload_file');
            const showFile = () => document.getElementById('ct-drop-text').innerHTML = file.files.length
                ? '<span class="name"></span> &middot; <u>change</u>' : 'Drop a file here or <u>browse</u> &middot; JPG, PNG or PDF';
            file.addEventListener('change', function() {
                showFile();
                if (file.files.length) drop.querySelector('.name').textContent = file.files[0].name;
            });
            ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
            ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
            drop.addEventListener('drop', function(e) {
                if (e.dataTransfer.files.length) { file.files = e.dataTransfer.files; file.dispatchEvent(new Event('change')); }
            });

            // Clear messages before sending
            form.addEventListener('submit', function(e) {
                const problems = [];
                if (!document.querySelector('input[name="action_selection"]:checked')) problems.push('choose a ticket type');
                if (!sum.value.trim()) problems.push('add a summary');
                if (!document.getElementById('long_description').value.trim()) problems.push('describe the issue');
                if (!document.querySelector('input[name="severity"]:checked')) problems.push('choose a priority');
                if (problems.length) {
                    e.preventDefault();
                    alert('Please ' + problems.join(', ') + '.');
                    return;
                }
                const b = document.getElementById('ct-submit');
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Creating...';
            });
        });
    </script>
</body>

</html>
