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

$uploadedfor = !empty($id) ? $id : ($associatenumber ?? '');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// The two kinds of account an associate keeps on file
$accountTypes = [
    'reimbursement' => ['label' => 'Reimbursement account', 'icon' => 'bi-receipt', 'hint' => 'Claims and advances are paid into this account.'],
    'savings'       => ['label' => 'Savings account', 'icon' => 'bi-piggy-bank', 'hint' => 'Salary, stipend and other payments are made to this account.'],
];
$PASSBOOK_FOLDER = '1S6uLPt5G7hX4Iacgzx73gqdXsO-uKA4R';
$PASSBOOK_MAX = 5 * 1024 * 1024;

/* ------------------------------------------------------------------ save */
if (($_POST['form-type'] ?? '') === 'bank_details') {
    $f = fn($k) => trim((string)($_POST[$k] ?? ''));
    $nature   = $f('account_nature');
    $acct     = preg_replace('/\s+/', '', $f('bank_account_number'));
    $acct2    = preg_replace('/\s+/', '', $f('bank_account_number_confirm'));
    $bank     = $f('bank_name');
    $ifsc     = strtoupper($f('ifsc_code'));
    $holder   = $f('account_holder_name');
    $natures  = $nature === 'both' ? array_keys($accountTypes) : [$nature];

    $errors = [];
    if (!$nature || array_diff($natures, array_keys($accountTypes))) $errors[] = 'Choose which account this is.';
    if (!preg_match('/^\d{6,20}$/', $acct)) $errors[] = 'The account number should have 6 to 20 digits only.';
    elseif ($acct !== $acct2) $errors[] = 'The two account numbers do not match.';
    if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) $errors[] = 'The IFSC code should look like SBIN0001234 (11 characters, the fifth is zero).';
    if (mb_strlen($bank) < 2 || mb_strlen($bank) > 120) $errors[] = 'Enter the name of the bank.';
    if (mb_strlen($holder) < 2 || mb_strlen($holder) > 120) $errors[] = 'Enter the account holder\'s name as printed in the passbook.';

    $file = $_FILES['passbook_page'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Upload the first page of the passbook or a cancelled cheque.';
    } elseif ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The document could not be uploaded. Please try again.';
    } else {
        $mime = function_exists('mime_content_type') ? mime_content_type($file['tmp_name']) : ($file['type'] ?? '');
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) $errors[] = 'The document must be a PDF, JPG or PNG.';
        if ($file['size'] > $PASSBOOK_MAX) $errors[] = 'The document must be 5 MB or smaller.';
    }

    if (!$errors) {
        $doclink = uploadeToDrive($file, $PASSBOOK_FOLDER, $uploadedfor . "_passbook_page_" . time());
        if ($doclink === null) {
            $errors[] = 'The document could not be saved to Drive. Please try again.';
        } else {
            $now = date('Y-m-d H:i:s');
            $transaction_id = time();
            $ok = true;
            pg_query($con, 'BEGIN');
            foreach ($natures as $n) {
                $r = pg_query_params(
                    $con,
                    "INSERT INTO bankdetails (bank_account_number, bank_name, ifsc_code, account_holder_name, passbook_page, updated_for, updated_by, updated_on, transaction_id, account_nature)
                     VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)",
                    [$acct, $bank, $ifsc, $holder, $doclink, $uploadedfor, $associatenumber ?? '', $now, $transaction_id, $n]
                );
                if (!$r || pg_affected_rows($r) !== 1) { $ok = false; break; }
            }
            pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
            if ($ok) {
                $names = array_map(fn($n) => strtolower($accountTypes[$n]['label']), $natures);
                $_SESSION['bank_flash'] = ['ok', 'Saved. Your ' . implode(' and ', $names) . ' ' . (count($names) > 1 ? 'are' : 'is') . ' updated (reference ' . $transaction_id . ').'];
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#'));
                exit;
            }
            $errors[] = 'Something went wrong while saving. Please try again.';
        }
    }
    $formError = $errors;
    $old = ['account_nature' => $nature, 'bank_name' => $bank, 'ifsc_code' => $ifsc, 'account_holder_name' => $holder, 'bank_account_number' => $acct];
}

$flash = $_SESSION['bank_flash'] ?? null;
unset($_SESSION['bank_flash']);

/* ------------------------------------------------------------------ current details */
$datafor = $fullname ?? '';
$m = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$uploadedfor]);
if ($m && pg_num_rows($m)) $datafor = pg_fetch_result($m, 0, 0);

$latestSubmissions = [];
foreach (array_keys($accountTypes) as $n) {
    $r = pg_query_params(
        $con,
        "SELECT b.bank_account_number, b.bank_name, b.ifsc_code, b.account_holder_name, b.updated_for, b.updated_by, b.updated_on, b.passbook_page,
                u.fullname AS updated_by_name
           FROM bankdetails b
           LEFT JOIN rssimyaccount_members u ON u.associatenumber = b.updated_by
          WHERE b.updated_for = $1 AND b.account_nature = $2
          ORDER BY b.updated_on DESC
          LIMIT 1",
        [$uploadedfor, $n]
    );
    $latestSubmissions[$n] = ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
}
$missing = array_keys(array_filter($latestSubmissions, fn($x) => !$x));
$mask = fn($a) => strlen($a) > 4 ? str_repeat('•', min(8, strlen($a) - 4)) . substr($a, -4) : $a;
$prefNature = $old['account_nature'] ?? ($missing[0] ?? '');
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
    <style>
        .bk [hidden] { display: none !important; }
        .bk { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; color: var(--ink); }
        .bk-card { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 20px 22px; margin-bottom: 18px; box-shadow: 0 1px 3px rgba(15, 23, 42, .04); }
        .bk .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
        .bk .btn-primary:hover { background: #2c58bb; border-color: #2c58bb; }
        .bk .btn-light { border-radius: 9px; }
        .acct-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; margin-bottom: 18px; }
        @media (max-width: 767px) { .acct-grid { grid-template-columns: 1fr; } }
        .acct { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; display: flex; flex-direction: column; }
        .acct-h { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; }
        .acct-h .ic { width: 38px; height: 38px; border-radius: 10px; background: var(--brand-soft); color: var(--brand); display: flex; align-items: center; justify-content: center; font-size: 1.15rem; }
        .acct-h .t { font-weight: 650; }
        .acct-h .s { font-size: .8rem; color: var(--sub); }
        .acct-num { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 1.25rem; letter-spacing: .06em; font-weight: 600; }
        .eye { border: 0; background: none; color: var(--sub); padding: 0 4px; }
        .eye:hover { color: var(--brand); }
        .kv { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 6px 10px; font-size: .9rem; margin: 10px 0 14px; }
        .kv .k { color: var(--sub); }
        .acct-f { margin-top: auto; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; border-top: 1px solid #eef1f5; padding-top: 12px; font-size: .8rem; color: var(--sub); }
        .acct-f .btn { font-size: .85rem; }
        .acct.empty { border-style: dashed; background: var(--soft); align-items: flex-start; }
        .acct.empty .msg { color: var(--sub); font-size: .9rem; margin-bottom: 12px; }
        .pill { white-space: nowrap; display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: .74rem; font-weight: 600; }
        .pill.ok { background: #e6f4ea; color: #1e6b3a; }
        .pill.warn { background: #fff4d6; color: #7a5600; }
        .sec-t { font-weight: 650; font-size: 1.05rem; margin: 0; }
        .sec-s { color: var(--sub); font-size: .88rem; margin-bottom: 16px; }
        .choices { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
        @media (max-width: 767px) { .choices { grid-template-columns: 1fr; } }
        .choice { position: relative; display: block; border: 1.5px solid var(--line); border-radius: 12px; padding: 12px 14px 12px 42px; cursor: pointer; transition: border-color .15s, background .15s; margin: 0; }
        .choice input { position: absolute; left: 14px; top: 15px; }
        .choice b { display: block; font-weight: 600; font-size: .92rem; }
        .choice span { font-size: .8rem; color: var(--sub); }
        .choice:has(input:checked) { border-color: var(--brand); background: var(--brand-soft); }
        .bk .form-label { font-weight: 600; font-size: .86rem; color: #334155; margin-bottom: 5px; }
        .bk #ifsc_code::placeholder { text-transform: none; }
        .bk .form-control, .bk .form-select { border-radius: 9px; border-color: #d5dde7; padding: .55rem .75rem; }
        .bk .form-control:focus { border-color: var(--brand); box-shadow: 0 0 0 3px rgba(53, 103, 214, .12); }
        .bk .form-text { font-size: .78rem; }
        .req { color: #dc2626; margin-left: 2px; }
        .ifsc-ok { color: #1e6b3a; }
        .match { font-size: .8rem; margin-top: 4px; min-height: 1.1em; }
        .match.ok { color: #1e6b3a; }
        .match.bad { color: #b91c1c; }
        .drop { border: 1.5px dashed #c9d3e1; border-radius: 12px; padding: 18px; text-align: center; background: var(--soft); cursor: pointer; transition: border-color .15s, background .15s; }
        .drop:hover, .drop.over { border-color: var(--brand); background: var(--brand-soft); }
        .drop i { font-size: 1.6rem; color: #94a3b8; }
        .drop .t { font-weight: 600; font-size: .9rem; margin-top: 4px; }
        .drop .s { font-size: .78rem; color: var(--sub); }
        .file-chip { display: none; align-items: center; gap: 10px; border: 1px solid var(--line); border-radius: 10px; padding: 8px 10px; background: #fff; }
        .file-chip.on { display: flex; }
        .file-chip img { width: 44px; height: 44px; object-fit: cover; border-radius: 6px; border: 1px solid var(--line); }
        .file-chip .pdf { width: 44px; height: 44px; border-radius: 6px; background: #fde8e8; color: #b91c1c; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
        .file-chip .n { font-size: .86rem; font-weight: 600; word-break: break-all; }
        .file-chip .z { font-size: .76rem; color: var(--sub); }
        .note { background: var(--soft); border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; font-size: .84rem; color: #475569; }
        .note i { color: var(--brand); }
        .actions { display: flex; align-items: center; gap: 10px; justify-content: flex-end; border-top: 1px solid #eef1f5; padding-top: 16px; margin-top: 8px; }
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

        <section class="section bk">

            <?php if ($flash): ?>
                <div class="alert alert-success alert-dismissible d-flex align-items-center gap-2" role="alert" style="border-radius:12px">
                    <i class="bi bi-check2-circle"></i><span><?php echo $h($flash[1]); ?></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if (!empty($formError)): ?>
                <div class="alert alert-danger alert-dismissible" role="alert" style="border-radius:12px">
                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle"></i> Please fix the following:</div>
                    <ul class="mb-0 ps-3"><?php foreach ($formError as $e): ?><li><?php echo $h($e); ?></li><?php endforeach; ?></ul>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php elseif ($missing && !$flash): ?>
                <div class="alert alert-warning d-flex align-items-center gap-2" role="alert" style="border-radius:12px">
                    <i class="bi bi-info-circle"></i>
                    <span>Your <?php echo $h(implode(' and ', array_map(fn($n) => strtolower($accountTypes[$n]['label']), $missing))); ?> <?php echo count($missing) > 1 ? 'are' : 'is'; ?> not on file yet. Add it below so payments are not delayed.</span>
                </div>
            <?php endif; ?>

            <!-- Accounts on file -->
            <div class="acct-grid">
                <?php foreach ($accountTypes as $n => $t): $a = $latestSubmissions[$n]; ?>
                    <?php if ($a): ?>
                        <div class="acct" data-nature="<?php echo $n; ?>">
                            <div class="acct-h">
                                <div class="ic"><i class="bi <?php echo $t['icon']; ?>"></i></div>
                                <div>
                                    <div class="t"><?php echo $h($t['label']); ?></div>
                                    <div class="s"><?php echo $h($t['hint']); ?></div>
                                </div>
                                <span class="pill ok ms-auto">On file</span>
                            </div>
                            <div class="d-flex align-items-center gap-1">
                                <span class="acct-num" data-full="<?php echo $h($a['bank_account_number']); ?>" data-masked="<?php echo $h($mask($a['bank_account_number'])); ?>"><?php echo $h($mask($a['bank_account_number'])); ?></span>
                                <button type="button" class="eye" title="Show the full number" aria-label="Show the full account number"><i class="bi bi-eye"></i></button>
                            </div>
                            <div class="kv">
                                <span class="k">Bank</span><span><?php echo $h($a['bank_name']); ?></span>
                                <span class="k">IFSC</span><span><?php echo $h($a['ifsc_code']); ?></span>
                                <span class="k">Holder</span><span><?php echo $h($a['account_holder_name']); ?></span>
                                <span class="k">Document</span>
                                <span><?php if (!empty($a['passbook_page'])): ?><a href="<?php echo $h($a['passbook_page']); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-text"></i> Passbook page</a><?php else: ?><span class="text-muted">—</span><?php endif; ?></span>
                            </div>
                            <div class="acct-f">
                                <span><i class="bi bi-clock-history"></i> Updated <?php echo $h(date('d M Y, g:i a', strtotime($a['updated_on']))); ?>
                                    by <?php echo $h(($a['updated_by_name'] ?: $a['updated_by']) ?: '—'); ?></span>
                                <button type="button" class="btn btn-light border btn-sm ms-auto js-update" data-nature="<?php echo $n; ?>"><i class="bi bi-pencil"></i> Change</button>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="acct empty" data-nature="<?php echo $n; ?>">
                            <div class="acct-h w-100">
                                <div class="ic"><i class="bi <?php echo $t['icon']; ?>"></i></div>
                                <div>
                                    <div class="t"><?php echo $h($t['label']); ?></div>
                                    <div class="s"><?php echo $h($t['hint']); ?></div>
                                </div>
                                <span class="pill warn ms-auto">Not added</span>
                            </div>
                            <div class="msg">No account added yet.</div>
                            <button type="button" class="btn btn-primary btn-sm js-update" data-nature="<?php echo $n; ?>"><i class="bi bi-plus-lg"></i> Add account</button>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <!-- Add or change -->
            <div class="bk-card" id="formCard">
                <h2 class="sec-t">Add or change bank details</h2>
                <div class="sec-s">The new details replace the ones on file for the account you choose. Earlier details are kept in the history.</div>

                <form action="#formCard" method="post" enctype="multipart/form-data" id="bank_details" novalidate>
                    <input type="hidden" name="form-type" value="bank_details">

                    <div class="mb-4">
                        <label class="form-label">Which account is this?<span class="req">*</span></label>
                        <div class="choices">
                            <?php foreach ($accountTypes as $n => $t): ?>
                                <label class="choice"><input class="form-check-input" type="radio" name="account_nature" value="<?php echo $n; ?>" required <?php echo $prefNature === $n ? 'checked' : ''; ?>>
                                    <b><?php echo $h($t['label']); ?></b><span><?php echo $h($t['hint']); ?></span></label>
                            <?php endforeach; ?>
                            <label class="choice"><input class="form-check-input" type="radio" name="account_nature" value="both" <?php echo $prefNature === 'both' ? 'checked' : ''; ?>>
                                <b>Use for both</b><span>One account for reimbursements and savings payments.</span></label>
                        </div>
                        <div class="invalid-feedback d-block" id="natureErr" hidden>Choose which account this is.</div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="ifsc_code" class="form-label">IFSC code<span class="req">*</span></label>
                            <input class="form-control" type="text" id="ifsc_code" style="text-transform:uppercase" name="ifsc_code" placeholder="e.g. SBIN0001234" maxlength="11" autocomplete="off" required pattern="[A-Za-z]{4}0[A-Za-z0-9]{6}" value="<?php echo $h($old['ifsc_code'] ?? ''); ?>">
                            <div class="form-text" id="ifscHelp">11 characters, printed on the passbook and cheque book. We fill in the bank name for you.</div>
                            <div class="invalid-feedback">Enter a valid IFSC code, e.g. SBIN0001234 (the fifth character is zero).</div>
                        </div>
                        <div class="col-md-6">
                            <label for="bank_name" class="form-label">Bank name<span class="req">*</span></label>
                            <input class="form-control" type="text" id="bank_name" name="bank_name" placeholder="Name of the bank" required minlength="2" maxlength="120" value="<?php echo $h($old['bank_name'] ?? ''); ?>">
                            <div class="form-text" id="branchHelp">&nbsp;</div>
                            <div class="invalid-feedback">Enter the name of the bank.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="bank_account_number" class="form-label">Account number<span class="req">*</span></label>
                            <input class="form-control" type="text" inputmode="numeric" id="bank_account_number" name="bank_account_number" placeholder="Enter the account number" autocomplete="off" required pattern="\d{6,20}" maxlength="20" value="<?php echo $h($old['bank_account_number'] ?? ''); ?>">
                            <div class="form-text">Digits only. Keep any zeros at the start.</div>
                            <div class="invalid-feedback">The account number should have 6 to 20 digits.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="bank_account_number_confirm" class="form-label">Confirm account number<span class="req">*</span></label>
                            <div class="input-group">
                                <input class="form-control" type="password" inputmode="numeric" id="bank_account_number_confirm" name="bank_account_number_confirm" placeholder="Type the account number again" autocomplete="off" required maxlength="20" style="border-top-right-radius:0;border-bottom-right-radius:0">
                                <button class="btn btn-light border" type="button" id="toggleConfirm" title="Show what you typed" style="border-radius:0 9px 9px 0"><i class="bi bi-eye"></i></button>
                            </div>
                            <div class="match" id="account_number_error" aria-live="polite"></div>
                        </div>

                        <div class="col-md-6">
                            <label for="account_holder_name" class="form-label">Account holder's name<span class="req">*</span></label>
                            <input class="form-control" type="text" id="account_holder_name" name="account_holder_name" placeholder="As printed in the passbook" required minlength="2" maxlength="120" value="<?php echo $h($old['account_holder_name'] ?? ($latestSubmissions['reimbursement']['account_holder_name'] ?? $latestSubmissions['savings']['account_holder_name'] ?? $datafor)); ?>">
                            <div class="form-text">Must match the bank's records, or the payment may bounce.</div>
                            <div class="invalid-feedback">Enter the account holder's name.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="passbook_page">Passbook first page or cancelled cheque<span class="req">*</span></label>
                            <input type="file" id="passbook_page" name="passbook_page" accept="application/pdf,image/jpeg,image/png,image/webp" required hidden>
                            <div class="drop" id="drop" tabindex="0" role="button" aria-label="Upload the passbook page">
                                <i class="bi bi-cloud-arrow-up"></i>
                                <div class="t">Drop the file here or click to choose</div>
                                <div class="s">PDF, JPG or PNG · up to 5 MB · name, account number and IFSC should be readable</div>
                            </div>
                            <div class="file-chip" id="fileChip">
                                <span id="fileThumb"></span>
                                <div class="flex-grow-1"><div class="n" id="fileName"></div><div class="z" id="fileSize"></div></div>
                                <button type="button" class="btn btn-sm btn-light border" id="fileChange">Change</button>
                            </div>
                            <div class="invalid-feedback d-block" id="fileErr" hidden></div>
                        </div>
                    </div>

                    <div class="note mt-4"><i class="bi bi-shield-lock"></i> Please check the details carefully. Payments go to this account until you change it again.</div>

                    <div class="actions">
                        <button type="reset" class="btn btn-light border" id="resetBtn">Clear</button>
                        <button type="submit" id="submit_button" class="btn btn-primary"><i class="bi bi-check2"></i> Save bank details</button>
                    </div>
                </form>
            </div>
        </section>

    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Saving -->
    <div class="modal fade" id="myModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content" style="border-radius:14px">
                <div class="modal-body text-center py-4">
                    <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Saving…</span></div>
                    <p class="mt-3 mb-0" id="loadingMessage">Saving your bank details.<br><span class="small text-muted">Please do not close or reload this page.</span></p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            'use strict';
            const $ = (s, r = document) => r.querySelector(s);
            const form = $('#bank_details');
            const acct = $('#bank_account_number'), acct2 = $('#bank_account_number_confirm'), matchMsg = $('#account_number_error');
            const ifsc = $('#ifsc_code'), bank = $('#bank_name'), branchHelp = $('#branchHelp');
            const file = $('#passbook_page'), drop = $('#drop'), chip = $('#fileChip'), fileErr = $('#fileErr');
            const MAX = <?php echo (int)$PASSBOOK_MAX; ?>;

            // show / hide the full account number on the cards
            document.querySelectorAll('.acct .eye').forEach((b) => b.addEventListener('click', () => {
                const n = b.parentElement.querySelector('.acct-num'), shown = n.textContent === n.dataset.full;
                n.textContent = shown ? n.dataset.masked : n.dataset.full;
                b.innerHTML = `<i class="bi ${shown ? 'bi-eye' : 'bi-eye-slash'}"></i>`;
                b.title = shown ? 'Show the full number' : 'Hide the number';
            }));

            // "Change" / "Add account" picks that account in the form
            document.querySelectorAll('.js-update').forEach((b) => b.addEventListener('click', () => {
                const r = form.querySelector(`input[name=account_nature][value="${b.dataset.nature}"]`);
                if (r) r.checked = true;
                $('#natureErr').hidden = true;
                $('#formCard').scrollIntoView({ behavior: 'smooth', block: 'start' });
                setTimeout(() => ifsc.focus({ preventScroll: true }), 400);
            }));
            form.querySelectorAll('input[name=account_nature]').forEach((r) => r.addEventListener('change', () => { $('#natureErr').hidden = true; }));

            // account number: digits only, and the two must match
            [acct, acct2].forEach((el) => el.addEventListener('input', () => {
                const v = el.value.replace(/\D/g, '');
                if (v !== el.value) el.value = v;
                checkMatch();
            }));
            acct2.addEventListener('paste', (e) => { e.preventDefault(); matchMsg.className = 'match bad'; matchMsg.textContent = 'Please type the number again instead of pasting.'; });
            function checkMatch() {
                if (!acct2.value) { matchMsg.textContent = ''; acct2.setCustomValidity(''); return true; }
                const ok = acct.value === acct2.value;
                matchMsg.className = 'match ' + (ok ? 'ok' : 'bad');
                matchMsg.innerHTML = ok ? '<i class="bi bi-check-circle"></i> Account numbers match' : (acct.value.startsWith(acct2.value) ? '' : '<i class="bi bi-x-circle"></i> Account numbers do not match');
                acct2.setCustomValidity(ok ? '' : 'mismatch');
                return ok;
            }
            $('#toggleConfirm').addEventListener('click', function () {
                const show = acct2.type === 'password';
                acct2.type = show ? 'text' : 'password';
                this.innerHTML = `<i class="bi ${show ? 'bi-eye-slash' : 'bi-eye'}"></i>`;
            });

            // IFSC: look up the bank and branch (public Razorpay IFSC directory); typing the name yourself always works
            let lastIfsc = '';
            ifsc.addEventListener('input', () => {
                ifsc.value = ifsc.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
                const v = ifsc.value;
                if (/^[A-Z]{4}0[A-Z0-9]{6}$/.test(v) && v !== lastIfsc) {
                    lastIfsc = v;
                    branchHelp.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Looking up the bank…';
                    fetch('https://ifsc.razorpay.com/' + v).then((r) => r.ok ? r.json() : Promise.reject(r.status)).then((d) => {
                        if (ifsc.value !== v) return;
                        if (d.BANK && (!bank.value || bank.dataset.auto === '1')) { bank.value = d.BANK; bank.dataset.auto = '1'; }
                        branchHelp.innerHTML = `<span class="ifsc-ok"><i class="bi bi-check-circle"></i> ${[d.BRANCH, d.CITY].filter(Boolean).map(esc).join(', ')}</span>`;
                        ifsc.classList.remove('is-invalid');
                    }).catch((s) => {
                        if (ifsc.value !== v) return;
                        branchHelp.innerHTML = s === 404 ? '<span class="text-danger">We could not find this IFSC code. Please check it.</span>' : 'Could not look up the bank. Please type its name.';
                    });
                } else if (v.length < 11) { branchHelp.innerHTML = '&nbsp;'; lastIfsc = ''; }
            });
            bank.addEventListener('input', () => { bank.dataset.auto = '0'; });
            const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            // passbook upload: click or drop, with a preview
            const pick = () => file.click();
            drop.addEventListener('click', pick);
            drop.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
            $('#fileChange').addEventListener('click', pick);
            ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
            ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('over'); }));
            drop.addEventListener('drop', (e) => { if (e.dataTransfer.files.length) { const dt = new DataTransfer(); dt.items.add(e.dataTransfer.files[0]); file.files = dt.files; showFile(); } });
            file.addEventListener('change', showFile);
            function fileProblem(f) {
                if (!f) return 'Upload the first page of the passbook or a cancelled cheque.';
                if (!/^(application\/pdf|image\/(jpeg|png|webp))$/.test(f.type)) return 'The document must be a PDF, JPG or PNG.';
                if (f.size > MAX) return 'The document must be 5 MB or smaller.';
                return '';
            }
            function showFile() {
                const f = file.files[0], p = f ? fileProblem(f) : '';
                fileErr.hidden = !p; fileErr.textContent = p;
                if (!f || p) { chip.classList.remove('on'); drop.hidden = false; if (p) file.value = ''; return; }
                $('#fileName').textContent = f.name;
                $('#fileSize').textContent = (f.size / 1024 < 1024 ? Math.round(f.size / 1024) + ' KB' : (f.size / 1048576).toFixed(1) + ' MB');
                $('#fileThumb').innerHTML = f.type.startsWith('image/') ? `<img src="${URL.createObjectURL(f)}" alt="">` : '<span class="pdf"><i class="bi bi-file-earmark-pdf"></i></span>';
                chip.classList.add('on'); drop.hidden = true;
            }

            $('#resetBtn').addEventListener('click', () => setTimeout(() => {
                chip.classList.remove('on'); drop.hidden = false; fileErr.hidden = true; matchMsg.textContent = ''; branchHelp.innerHTML = '&nbsp;'; lastIfsc = '';
                form.classList.remove('was-validated');
            }));

            // check everything before sending
            form.addEventListener('submit', (e) => {
                const natureOk = !!form.querySelector('input[name=account_nature]:checked');
                $('#natureErr').hidden = natureOk;
                checkMatch();
                if (acct2.value === '') acct2.setCustomValidity('empty');
                const p = fileProblem(file.files[0]);
                fileErr.hidden = !p; fileErr.textContent = p;
                form.classList.add('was-validated');
                if (!natureOk || p || !form.checkValidity()) {
                    e.preventDefault();
                    if (!checkMatch() && acct2.value) { matchMsg.className = 'match bad'; matchMsg.innerHTML = '<i class="bi bi-x-circle"></i> Account numbers do not match'; }
                    if (acct2.value === '') { matchMsg.className = 'match bad'; matchMsg.textContent = 'Type the account number again.'; }
                    const first = !natureOk ? form.querySelector('.choices') : (form.querySelector(':invalid:not([hidden])') || (p ? drop : null));
                    if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (first.focus) first.focus({ preventScroll: true }); }
                    acct2.setCustomValidity(acct2.value && acct.value !== acct2.value ? 'mismatch' : '');
                    return;
                }
                new bootstrap.Modal('#myModal').show();
                $('#submit_button').disabled = true;
            });
            if (location.hash === '#formCard' || document.querySelector('.alert-danger')) $('#formCard').scrollIntoView({ block: 'start' });
        })();
    </script>
</body>

</html>
