<?php
/**
 * Reimbursement – submit a claim with one or more bills (and, when switched on, Mediclaim).
 * Each bill can have several documents; bills are read with Gemini (reimbursement_ocr.php) to fill in the details.
 * The claim row (claim) keeps the claim number, total and status, so the approval page works as before;
 * the bills are in claim_items (migrations/claim_items.sql). Settings: reimbursement_config.php
 */
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$CFG = require __DIR__ . '/reimbursement_config.php';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$itemsReady = (bool)@pg_query($con, "SELECT 1 FROM claim_items LIMIT 0");
$isActive = ($filterstatus ?? '') === 'Active';

function rb_json(array $data, int $code = 200): void
{
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------------------------------------------------------- bills claimed before (duplicate check) */
if (($_POST['action'] ?? '') === 'check_bills') {
    $nos = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), (array)($_POST['bill_no'] ?? [])))));
    $found = [];
    if ($nos) {
        $arr = '{' . implode(',', array_map(fn($x) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], mb_strtolower($x)) . '"', $nos)) . '}';
        $sql = $itemsReady
            ? "SELECT ci.bill_no, c.reimbid, COALESCE(c.claimstatus, 'Under review') AS status, ci.amount
               FROM claim_items ci JOIN claim c ON c.reimbid = ci.reimbid
               WHERE c.registrationid = $1 AND lower(trim(ci.bill_no)) = ANY($2::text[]) AND COALESCE(c.claimstatus, '') NOT IN ('Rejected', 'Withdrawn')
               UNION ALL "
            : "";
        // older claims kept the bill numbers as a comma-separated list
        $sql .= "SELECT trim(b) AS bill_no, c.reimbid, COALESCE(c.claimstatus, 'Under review'), c.totalbillamount
                 FROM claim c, unnest(string_to_array(c.billno, ',')) AS b
                 WHERE c.registrationid = $1 AND lower(trim(b)) = ANY($2::text[]) AND COALESCE(c.claimstatus, '') NOT IN ('Rejected', 'Withdrawn')";
        $r = @pg_query_params($con, $sql, [$associatenumber, $arr]);
        $seen = [];
        foreach (($r ? pg_fetch_all($r) : []) ?: [] as $row) {
            $k = mb_strtolower(trim($row['bill_no'])) . '|' . $row['reimbid'];
            if (isset($seen[$k])) continue;
            $seen[$k] = 1;
            $found[] = ['bill_no' => trim($row['bill_no']), 'reimbid' => $row['reimbid'], 'status' => $row['status'] ?? $row['coalesce'] ?? ''];
        }
    }
    rb_json(['success' => true, 'found' => $found]);
}

/* ---------------------------------------------------------------- submit */
if (($_POST['form-type'] ?? '') === 'reimbursementapply') {
    ob_start();
    if (!$isActive) rb_json(['success' => false, 'message' => 'Only active associates can submit claims.'], 403);
    if (!$itemsReady) rb_json(['success' => false, 'message' => 'Claims with several bills are not set up yet. Please contact the administration.'], 503);
    $type = ($_POST['type'] ?? 'Reimbursement') === 'Mediclaim' ? 'Mediclaim' : 'Reimbursement';
    if ($type === 'Mediclaim' && empty($CFG['mediclaim_enabled'])) rb_json(['success' => false, 'message' => 'Mediclaim is not available yet.'], 400);
    if ((int)($_POST['ack'] ?? 0) !== 1) rb_json(['success' => false, 'message' => 'Please accept the declaration.'], 400);

    $heads = $type === 'Mediclaim' ? $CFG['mediclaim_bill_types'] : $CFG['heads'];
    $items = array_values((array)($_POST['items'] ?? []));
    if (!$items) rb_json(['success' => false, 'message' => 'Please add at least one bill.'], 400);
    if (count($items) > $CFG['max_bills']) rb_json(['success' => false, 'message' => "Please add at most {$CFG['max_bills']} bills in one claim."], 400);

    $clean = [];
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $head = trim((string)($it['head'] ?? ''));
        $amount = round((float)str_replace(',', '', (string)($it['amount'] ?? '0')), 2);
        $billNo = mb_substr(trim((string)($it['bill_no'] ?? '')), 0, 60);
        $date = trim((string)($it['bill_date'] ?? ''));
        $details = mb_substr(trim((string)($it['details'] ?? '')), 0, 1000);
        if (!in_array($head, $heads, true)) rb_json(['success' => false, 'message' => "Bill $n: please choose the " . ($type === 'Mediclaim' ? 'bill type' : 'claim head') . '.'], 400);
        if ($amount <= 0 || $amount > $CFG['max_bill_amount']) rb_json(['success' => false, 'message' => "Bill $n: please enter the amount."], 400);
        if ($billNo === '') rb_json(['success' => false, 'message' => "Bill $n: please enter the bill number."], 400);
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d'))) rb_json(['success' => false, 'message' => "Bill $n: the bill date is not valid."], 400);
        if ($type === 'Reimbursement' && $details === '') rb_json(['success' => false, 'message' => "Bill $n: please write the purpose of the expense."], 400);
        $files = [];
        $up = $_FILES["docs_$i"] ?? null;
        if ($up && is_array($up['name'])) {
            foreach ($up['name'] as $k => $name) {
                if (($up['error'][$k] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                if ($up['size'][$k] > $CFG['max_file_mb'] * 1048576) rb_json(['success' => false, 'message' => "Bill $n: \"$name\" is larger than {$CFG['max_file_mb']} MB."], 400);
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name'][$k]);
                if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) rb_json(['success' => false, 'message' => "Bill $n: \"$name\" must be a photo or a PDF."], 400);
                $files[] = ['name' => $name, 'type' => $mime, 'tmp_name' => $up['tmp_name'][$k], 'error' => 0, 'size' => $up['size'][$k]];
            }
        }
        if (!$files) rb_json(['success' => false, 'message' => "Bill $n: please attach the bill."], 400);
        if (count($files) > $CFG['max_files_per_bill']) rb_json(['success' => false, 'message' => "Bill $n: please attach at most {$CFG['max_files_per_bill']} files."], 400);
        $ocr = json_decode((string)($it['ocr'] ?? ''), true);
        $clean[] = [
            'head' => $head, 'amount' => $amount, 'bill_no' => $billNo, 'bill_date' => $date ?: null, 'details' => $details,
            'vendor' => mb_substr(trim((string)($it['vendor'] ?? '')), 0, 120) ?: null, 'files' => $files,
            'ocr' => is_array($ocr) ? array_intersect_key($ocr, array_flip(['amount', 'bill_no', 'bill_date', 'vendor'])) : null,
        ];
    }

    $meta = null;
    if ($type === 'Mediclaim') {
        $m = fn($k) => mb_substr(trim((string)($_POST['medi'][$k] ?? '')), 0, 200);
        $meta = ['relation' => $m('relation'), 'patient_name' => $m('patient_name'), 'patient_age' => $m('patient_age'), 'hospital' => $m('hospital'),
            'doctor' => $m('doctor'), 'doctor_reg_no' => $m('doctor_reg_no'), 'illness' => $m('illness'),
            'treatment_from' => $m('treatment_from'), 'treatment_to' => $m('treatment_to')];
        if (!in_array($meta['relation'], $CFG['mediclaim_relations'], true) || $meta['patient_name'] === '' || $meta['hospital'] === '' || $meta['illness'] === '' || $meta['treatment_from'] === '') {
            rb_json(['success' => false, 'message' => 'Please fill in the patient and treatment details.'], 400);
        }
    }

    // upload the documents
    $claimid = 'RSC' . time();
    $applicantid = $associatenumber ?? '';
    foreach ($clean as $i => &$c) {
        $c['links'] = [];
        foreach ($c['files'] as $k => $file) {
            $link = uploadeToDrive($file, $CFG['drive_folder'], "doc_{$claimid}_{$applicantid}_b" . ($i + 1) . '_' . ($k + 1));
            if (!$link) rb_json(['success' => false, 'message' => 'A document could not be uploaded. Please try again.'], 502);
            $c['links'][] = ['name' => $file['name'], 'link' => $link];
        }
    }
    unset($c);

    $total = array_sum(array_column($clean, 'amount'));
    $uniqueHeads = array_values(array_unique(array_column($clean, 'head')));
    $headText = count($uniqueHeads) === 1 ? $uniqueHeads[0] : implode(', ', $uniqueHeads);
    $detailText = count($clean) === 1 ? $clean[0]['details']
        : implode('; ', array_map(fn($c, $i) => 'Bill ' . ($i + 1) . ': ' . $c['head'] . ($c['details'] !== '' ? ' – ' . $c['details'] : '') . ' (Rs ' . number_format($c['amount'], 2) . ')', $clean, array_keys($clean)));
    if ($type === 'Mediclaim') $detailText = "Patient: {$meta['patient_name']} ({$meta['relation']}), {$meta['illness']}, {$meta['hospital']}. " . $detailText;
    $now = date('Y-m-d H:i:s');
    $year = (date('m') >= 1 && date('m') <= 3) ? (date('Y') - 1) . '-' . date('Y') : date('Y') . '-' . (date('Y') + 1);

    pg_query($con, 'BEGIN');
    $ok = (bool)pg_query_params(
        $con,
        "INSERT INTO claim (timestamp, reimbid, registrationid, selectclaimheadfromthelistbelow, claimheaddetails, billno, currency, totalbillamount,
                            uploadeddocuments, ack, year, claim_type, item_count, claim_meta)
         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14)",
        [$now, $claimid, $applicantid, mb_substr($headText, 0, 250), $detailText, implode(', ', array_column($clean, 'bill_no')), 'INR', $total,
            $clean[0]['links'][0]['link'], 1, $year, $type, count($clean), $meta ? json_encode($meta) : null]
    );
    foreach ($clean as $i => $c) {
        if (!$ok) break;
        $ok = (bool)pg_query_params(
            $con,
            "INSERT INTO claim_items (reimbid, line_no, claim_head, details, bill_no, bill_date, vendor, amount, currency, documents, read_from_bill)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, 'INR', $9, $10)",
            [$claimid, $i + 1, $c['head'], $c['details'] ?: null, $c['bill_no'], $c['bill_date'], $c['vendor'], $c['amount'],
                json_encode($c['links'], JSON_UNESCAPED_UNICODE), $c['ocr'] ? json_encode($c['ocr']) : null]
        );
    }
    pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    if (!$ok) rb_json(['success' => false, 'message' => 'The claim could not be saved. Please try again.'], 500);

    if (!empty($email)) {
        sendEmail("claimapply", array(
            "reimbid" => $claimid,
            "registrationid" => $associatenumber,
            "fullname" => $fullname,
            "totalbillamount" => number_format($total, 2, '.', ''),
            "currency" => 'INR',
            "timestamp" => date("d/m/Y g:i a", strtotime($now))
        ), $email);
    }
    rb_json(['success' => true, 'claim_no' => $claimid, 'total' => $total, 'bills' => count($clean)]);
}

/* ---------------------------------------------------------------- page data */
$bank = null;
$r = pg_query_params(
    $con,
    "SELECT bank_account_number, bank_name, ifsc_code, account_holder_name, updated_by, updated_on, passbook_page
     FROM bankdetails WHERE updated_for = $1 AND account_nature = 'reimbursement' ORDER BY updated_on DESC LIMIT 1",
    [$associatenumber]
);
if ($r && pg_num_rows($r)) $bank = pg_fetch_assoc($r);
$recent = [];
$r = @pg_query_params($con, "SELECT reimbid, timestamp, totalbillamount, COALESCE(claimstatus, 'Under review') AS status, item_count
                             FROM claim WHERE registrationid = $1 ORDER BY timestamp DESC LIMIT 3", [$associatenumber]);
if ($r) $recent = pg_fetch_all($r) ?: [];
$mask = fn($n) => $n ? '•••• ' . substr(preg_replace('/\s+/', '', $n), -4) : '';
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
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        .rb { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; --ok: #2f855a; --ok-soft: #edf7f1; color: var(--ink); }
        .rb-card { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 20px 22px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(15, 23, 42, .04); }
        .rb-h { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
        .rb-h .n { width: 32px; height: 32px; border-radius: 9px; background: var(--brand-soft); color: var(--brand); font-weight: 700; display: flex; align-items: center; justify-content: center; flex: 0 0 auto; }
        .rb-h h5 { margin: 0; font-size: 1.05rem; font-weight: 650; color: var(--ink); }
        .rb-h p { margin: 0; font-size: .85rem; color: var(--sub); }
        .rb label.l { font-size: .85rem; font-weight: 600; color: #334155; margin-bottom: 5px; display: block; }
        .rb label.l .req { color: #c2410c; margin-left: 2px; }
        .rb label.l .opt { color: var(--sub); font-weight: 400; font-size: .78rem; margin-left: 4px; }
        .rb .form-control, .rb .form-select { border-radius: 9px; border-color: #d5dde7; }
        .rb .form-control:focus, .rb .form-select:focus { border-color: #8fb0ef; box-shadow: 0 0 0 .2rem rgba(53, 103, 214, .12); }
        .rb .from-bill { background-color: #fff8d6 !important; }
        .rb .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
        .rb .btn-primary:hover { background: #2c58bb; border-color: #2c58bb; }
        .rb .btn-light { border-radius: 9px; }
        /* claim type */
        .types { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        @media (max-width: 575px) { .types { grid-template-columns: minmax(0, 1fr); } }
        .type { position: relative; }
        .type input { position: absolute; inset: 0; opacity: 0; cursor: pointer; z-index: 2; margin: 0; }
        .type input:disabled { cursor: not-allowed; }
        .type .box { display: flex; gap: 12px; align-items: flex-start; border: 1.5px solid var(--line); border-radius: 12px; padding: 14px; height: 100%; transition: all .15s; }
        .type .box i { font-size: 1.4rem; color: var(--brand); }
        .type .box b { display: block; }
        .type .box span { display: block; font-size: .82rem; color: var(--sub); }
        .type input:checked + .box { border-color: var(--brand); background: var(--brand-soft); }
        .type input:disabled + .box { opacity: .6; background: var(--soft); }
        .type .soon { font-size: .7rem; font-weight: 700; background: #fff4d6; color: #8a5a00; border-radius: 10px; padding: 1px 8px; margin-left: 6px; vertical-align: 1px; }
        /* drop zones */
        .drop { border: 1.5px dashed #c5d0de; border-radius: 12px; background: var(--soft); text-align: center; padding: 18px; cursor: pointer; transition: all .15s; }
        .drop:hover, .drop.drag { border-color: var(--brand); background: var(--brand-soft); }
        .drop i { font-size: 1.6rem; color: var(--brand); }
        .rb-phone { display: flex; gap: 10px; align-items: center; border: 1px solid var(--line, #e3e8ef); border-radius: 12px; padding: 10px 14px; font-size: .88rem; background: #fff; }
        .rb-phone > i { font-size: 1.3rem; color: var(--brand); }
        .rb-phone .pl-btn { margin-left: auto; }
        .pl-on-phone .rb-phone { display: none !important; }
        .drop b { display: block; margin-top: 4px; }
        .drop span { font-size: .82rem; color: var(--sub); }
        .drop.sm { padding: 10px; text-align: left; display: flex; align-items: center; gap: 10px; }
        .drop.sm i { font-size: 1.2rem; }
        .drop.sm b { display: inline; margin: 0; font-size: .88rem; }
        /* bill cards */
        .bill { border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px; background: #fff; animation: rbIn .2s ease; }
        @keyframes rbIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }
        .bill-top { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
        .bill-top .t { font-weight: 650; }
        .bill-top .amt { margin-left: auto; font-weight: 700; color: var(--ink); }
        .bill-top .x { border: 0; background: none; color: #94a3b8; font-size: 1.2rem; line-height: 1; padding: 2px 4px; border-radius: 6px; }
        .bill-top .x:hover { color: #dc2626; background: #fef2f2; }
        .files { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .file { display: flex; align-items: center; gap: 8px; border: 1px solid var(--line); border-radius: 9px; padding: 5px 8px; font-size: .8rem; background: var(--soft); max-width: 100%; }
        .file img { width: 34px; height: 34px; object-fit: cover; border-radius: 6px; }
        .file .ic { font-size: 1.3rem; color: #b91c1c; }
        .file .nm { max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .file button { border: 0; background: none; color: #94a3b8; padding: 0 2px; }
        .file button:hover { color: #dc2626; }
        .ocr { font-size: .8rem; margin-top: 8px; border-radius: 8px; padding: 6px 10px; display: none; }
        .ocr.on { display: block; }
        .ocr.busy { background: #eef4ff; color: #2a4f9e; }
        .ocr.ok { background: var(--ok-soft); color: #1f5e3d; }
        .ocr.warn { background: #fff6e5; color: #7a5a12; }
        .ocr a { color: inherit; text-decoration: underline; }
        .add-bill { border: 1.5px dashed #c5d0de; background: #fff; border-radius: 12px; width: 100%; padding: 10px; color: var(--brand); font-weight: 600; }
        .add-bill:hover { background: var(--brand-soft); border-color: var(--brand); }
        /* summary */
        .sum { position: sticky; top: 80px; }
        .sum .total { font-size: 1.8rem; font-weight: 700; color: var(--ink); line-height: 1.1; }
        .sum .total small { font-size: .9rem; color: var(--sub); font-weight: 500; }
        .sum ul { list-style: none; padding: 0; margin: 12px 0; max-height: 260px; overflow: auto; }
        .sum li { display: flex; justify-content: space-between; gap: 10px; font-size: .86rem; padding: 6px 0; border-bottom: 1px dashed var(--line); }
        .sum li span:first-child { color: #475569; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .sum li.empty { color: var(--sub); border: 0; }
        .bank { font-size: .84rem; background: var(--soft); border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; }
        .bank.missing { background: #fff6e5; border-color: #f5e2b3; color: #7a5a12; }
        .recent a { font-size: .84rem; }
        .rv-table td, .rv-table th { font-size: .86rem; vertical-align: top; }
        .rv-total { font-size: 1.15rem; font-weight: 700; }
        .decl { font-size: .82rem; color: #475569; background: var(--soft); border-radius: 10px; padding: 10px 12px; }
        .dup { font-size: .84rem; }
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

        <section class="section rb">
            <?php if (!$isActive): ?>
                <div class="alert alert-warning">Only active associates can submit claims. You can still <a href="reimbursementstatus.php">track your earlier claims</a>.</div>
            <?php elseif (!$itemsReady): ?>
                <div class="alert alert-warning">The new claim form is not set up yet. Please ask the administration to run <code>migrations/claim_items.sql</code>.</div>
            <?php endif; ?>
            <div class="row g-3">
                <div class="col-lg-8">
                    <form id="claimForm" novalidate>
                        <fieldset <?php echo (!$isActive || !$itemsReady) ? 'disabled' : ''; ?>>
                            <!-- 1. type -->
                            <div class="rb-card">
                                <div class="rb-h"><div class="n">1</div><div><h5>What are you claiming?</h5><p>One claim can have as many bills as you need.</p></div></div>
                                <div class="types">
                                    <label class="type"><input type="radio" name="type" value="Reimbursement" checked>
                                        <span class="box"><i class="bi bi-receipt"></i><span><b>Reimbursement</b><span>Work expenses you paid for – travel, meetings, office items, training…</span></span></span></label>
                                    <label class="type"><input type="radio" name="type" value="Mediclaim" <?php echo empty($CFG['mediclaim_enabled']) ? 'disabled' : ''; ?>>
                                        <span class="box"><i class="bi bi-heart-pulse"></i><span><b>Mediclaim <?php if (empty($CFG['mediclaim_enabled'])): ?><span class="soon">Coming soon</span><?php endif; ?></b>
                                                <span>Medical bills for you or your family</span></span></span></label>
                                </div>
                            </div>

                            <!-- Mediclaim: patient and treatment -->
                            <div class="rb-card" id="mediCard" hidden>
                                <div class="rb-h"><div class="n"><i class="bi bi-person-heart"></i></div><div><h5>Patient &amp; treatment</h5><p>Who was treated, where and for what.</p></div></div>
                                <div class="row g-3">
                                    <div class="col-sm-4"><label class="l" for="m_relation">Patient is <span class="req">*</span></label>
                                        <select class="form-select" id="m_relation" name="medi[relation]" data-medi>
                                            <option value="">Select</option>
                                            <?php foreach ($CFG['mediclaim_relations'] as $x): ?><option><?php echo $h($x); ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-sm-5"><label class="l" for="m_name">Patient name <span class="req">*</span></label><input class="form-control" id="m_name" name="medi[patient_name]" data-medi></div>
                                    <div class="col-sm-3"><label class="l" for="m_age">Age</label><input class="form-control" id="m_age" name="medi[patient_age]" type="number" min="0" max="120"></div>
                                    <div class="col-sm-6"><label class="l" for="m_hosp">Hospital / clinic <span class="req">*</span></label><input class="form-control" id="m_hosp" name="medi[hospital]" data-medi></div>
                                    <div class="col-sm-6"><label class="l" for="m_ill">Illness / reason <span class="req">*</span></label><input class="form-control" id="m_ill" name="medi[illness]" data-medi></div>
                                    <div class="col-sm-6"><label class="l" for="m_doc">Treating doctor</label><input class="form-control" id="m_doc" name="medi[doctor]"></div>
                                    <div class="col-sm-6"><label class="l" for="m_reg">Doctor's registration no.</label><input class="form-control" id="m_reg" name="medi[doctor_reg_no]"></div>
                                    <div class="col-sm-6"><label class="l" for="m_from">Treatment from <span class="req">*</span></label><input class="form-control" id="m_from" name="medi[treatment_from]" type="date" max="<?php echo date('Y-m-d'); ?>" data-medi></div>
                                    <div class="col-sm-6"><label class="l" for="m_to">Treatment to</label><input class="form-control" id="m_to" name="medi[treatment_to]" type="date" max="<?php echo date('Y-m-d'); ?>"></div>
                                </div>
                            </div>

                            <!-- 2. bills -->
                            <div class="rb-card">
                                <div class="rb-h"><div class="n">2</div><div><h5>Bills</h5><p>Add each bill with its document. We read the bill and fill in the details – please check them.</p></div></div>
                                <div class="drop mb-3" id="bulkDrop" role="button" tabindex="0">
                                    <i class="bi bi-cloud-arrow-up"></i>
                                    <b>Drop several bills here, or click to choose</b>
                                    <span>Each file becomes a bill. Photos or PDFs, up to <?php echo (int)$CFG['max_file_mb']; ?> MB each.</span>
                                    <input type="file" id="bulkInput" accept="image/*,application/pdf" multiple hidden>
                                </div>
                                <div class="rb-phone mb-3">
                                    <i class="bi bi-phone"></i>
                                    <span>Bills on paper? <b>Photograph them with your phone</b> – scan a QR code and each photo appears here as a bill.</span>
                                    <button type="button" class="btn btn-outline-primary btn-sm pl-btn" data-slot="bill"><i class="bi bi-qr-code"></i> Use phone</button>
                                </div>
                                <div id="bills"></div>
                                <button type="button" class="add-bill" id="addBill"><i class="bi bi-plus-lg"></i> Add a bill</button>
                            </div>
                        </fieldset>
                    </form>
                </div>

                <!-- Summary -->
                <div class="col-lg-4">
                    <div class="sum">
                        <div class="rb-card">
                            <div class="small text-muted">Total claim</div>
                            <div class="total" id="sumTotal">₹0.00</div>
                            <div class="small text-muted" id="sumCount">No bills yet</div>
                            <ul id="sumList"></ul>
                            <div class="bank <?php echo $bank ? '' : 'missing'; ?> mb-3">
                                <?php if ($bank): ?>
                                    <div class="small text-muted mb-1">Paid to your reimbursement account</div>
                                    <b><?php echo $h($bank['bank_name']); ?></b> · <?php echo $h($mask($bank['bank_account_number'])); ?><br>
                                    <span class="text-muted"><?php echo $h($bank['account_holder_name']); ?> · IFSC <?php echo $h($bank['ifsc_code']); ?></span>
                                    <div class="mt-1"><a href="bankdetails.php" class="small">Change bank details</a></div>
                                <?php else: ?>
                                    <i class="bi bi-exclamation-triangle"></i> No reimbursement bank account on record. <a href="bankdetails.php">Add your bank details</a> so we can pay you.
                                <?php endif; ?>
                            </div>
                            <button type="button" class="btn btn-primary w-100 py-2" id="reviewBtn" <?php echo (!$isActive || !$itemsReady) ? 'disabled' : ''; ?>>
                                <i class="bi bi-eye"></i> Review &amp; submit</button>
                        </div>
                        <div class="rb-card recent">
                            <div class="d-flex justify-content-between align-items-center mb-2"><b>Your recent claims</b><a href="reimbursementstatus.php">Track all</a></div>
                            <?php if (!$recent): ?><div class="small text-muted">No claims yet.</div><?php endif; ?>
                            <?php foreach ($recent as $c): ?>
                                <div class="d-flex justify-content-between small py-1">
                                    <span><a href="reimbursementstatus.php?reimbid=<?php echo urlencode($c['reimbid']); ?>"><?php echo $h($c['reimbid']); ?></a>
                                        <span class="text-muted">· <?php echo date('d M', strtotime($c['timestamp'])); ?></span></span>
                                    <span>₹<?php echo $h(number_format((float)$c['totalbillamount'], 2)); ?> · <span class="text-muted"><?php echo $h($c['status']); ?></span></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Review -->
    <div class="modal fade" id="reviewModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content" style="border-radius:16px">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title mb-0">Review your claim</h5>
                        <div class="small text-muted" id="rvSub"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="rvMedi"></div>
                    <div id="rvDup"></div>
                    <div class="table-responsive">
                        <table class="table rv-table align-middle">
                            <thead class="table-light"><tr><th>#</th><th>Head</th><th>Bill</th><th>Purpose</th><th class="text-center">Files</th><th class="text-end">Amount</th></tr></thead>
                            <tbody id="rvBody"></tbody>
                            <tfoot><tr><td colspan="5" class="text-end rv-total">Total</td><td class="text-end rv-total" id="rvTotal"></td></tr></tfoot>
                        </table>
                    </div>
                    <div class="decl">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ack" value="1">
                            <label class="form-check-label" for="ack">I authorise the Insurer/TPA to audit/investigate my claims and to share the claim details with Government authorities/IRDA
                                for audit requirements. I certify that all the information in this claim is true and correct. If it is found to be false, or if the claim
                                documents are found to be manipulated, I understand and agree that RSSI will start appropriate disciplinary proceedings, which may also lead
                                to the termination of my association with RSSI.</label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal"><i class="bi bi-pencil"></i> Edit</button>
                    <button type="button" class="btn btn-primary px-4" id="submitBtn" disabled><i class="bi bi-send"></i> Submit claim</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        window.RB = <?php echo json_encode([
            'heads' => $CFG['heads'], 'mediTypes' => $CFG['mediclaim_bill_types'], 'mediEnabled' => (bool)$CFG['mediclaim_enabled'],
            'maxBills' => (int)$CFG['max_bills'], 'maxFiles' => (int)$CFG['max_files_per_bill'], 'maxMb' => (int)$CFG['max_file_mb'],
            'today' => date('Y-m-d'), 'hasBank' => (bool)$bank,
        ]); ?>;
    </script>
    <script src="reimbursement.js?v=1.1.0"></script>
    <script src="../assets_new/js/phone-link.js?v=1.0.0"></script>
    <script>
        PhoneLink.init({
            purpose: 'reimbursement',
            slots: { bill: { label: 'Bill', multi: true, button: false, intro: 'Take one photo per bill on the phone. Each one is added here as a new bill and read automatically.', onFile: (file) => window.RBAddFiles && window.RBAddFiles([file]) } },
        });
    </script>
</body>

</html>
