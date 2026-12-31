<?php
/*
 * Third Party Payments – one page for the whole flow.
 *   New request      : anyone with access to this page submits a vendor bill.
 *   My requests      : what I submitted and where each one is.
 *   Process payments : people whose role has third_party_processing.php in the Access Panel (and Admin)
 *                      record the payment, close it, or reject it.
 * Flow: Pending → Paid → Closed, or Rejected. third_party_processing.php now opens the Process tab here.
 */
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

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$me = (string)$associatenumber;
$isAdmin = ($role ?? '') === 'Admin';
$self = 'third_party_submission.php';
$driveFolderId = "1MPw1VqHe_dvY3bZ-O1EWYYRsXGEx2wilyEGaCdHOq4HG2Fhg8qgNWfOejgB0USBGfZJNlnsC";

// Who can process: Admin, or a role given third_party_processing.php in the Access Panel
require_once __DIR__ . '/config/menu_config.php';
$canProcess = $isAdmin;
if (!$canProcess) {
    $reg = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['third_party_processing.php']);
    $canProcess = $reg && pg_num_rows($reg) > 0 && class_exists('MenuConfig') && MenuConfig::canAccessPage('third_party_processing.php');
}
// Optional column for the reason a request was rejected (migrations/third_party_payments_reject_reason.sql)
$hasReason = (bool)@pg_fetch_result(@pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'third_party_payments' AND column_name = 'reject_reason'"), 0, 0);

// Academic years (April–March)
$ayStart = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$currentAY = $ayStart . '-' . ($ayStart + 1);
$years = [];
for ($i = 0; $i < 5; $i++) $years[] = ($ayStart - $i) . '-' . ($ayStart - $i + 1);
$categories = ['Services', 'Goods', 'Rent', 'Maintenance', 'Subscription', 'Other'];
$modes = ['NEFT', 'RTGS', 'IMPS', 'UPI', 'Cheque', 'Cash', 'Other'];

$flash = function (string $type, string $msg) { $_SESSION['tp_flash'] = [$type, $msg]; };
$back = function (array $q = []) use ($self) {
    header('Location: ' . $self . ($q ? '?' . http_build_query($q) : ''));
    exit;
};

// ---------- Vendor look-up (type-ahead) ----------
if (($_GET['ajax'] ?? '') === 'vendors') {
    header('Content-Type: application/json');
    $q = trim((string)($_GET['q'] ?? ''));
    $out = [];
    if (mb_strlen($q) >= 2) {
        $r = pg_query_params($con, "SELECT vendor_id, vendor_name, contact_number, email, address, gst_number, bank_account_no, bank_name, ifsc_code, usage_count, last_used_date
                                    FROM third_party_vendors
                                    WHERE vendor_name ILIKE $1 AND COALESCE(is_active, true)
                                    ORDER BY usage_count DESC NULLS LAST, last_used_date DESC NULLS LAST LIMIT 12", ['%' . $q . '%']);
        foreach (pg_fetch_all($r) ?: [] as $v) {
            $out[] = [
                'id' => (int)$v['vendor_id'], 'name' => $v['vendor_name'], 'contact' => $v['contact_number'], 'email' => $v['email'],
                'address' => $v['address'], 'gst' => $v['gst_number'], 'account' => $v['bank_account_no'], 'bank' => $v['bank_name'],
                'ifsc' => $v['ifsc_code'], 'used' => (int)$v['usage_count'],
                'last' => $v['last_used_date'] ? date('d M Y', strtotime($v['last_used_date'])) : null,
            ];
        }
    }
    echo json_encode($out);
    exit;
}

$action = $_POST['action'] ?? (isset($_POST['update_payment']) ? 'pay' : (isset($_POST['export']) ? 'export' : ''));

// ---------- Submit a new request ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit') {
    $vendorName = trim((string)($_POST['vendor_name'] ?? ''));
    $selectedVendorId = trim((string)($_POST['selected_vendor_id'] ?? ''));
    $d = [
        'contact' => trim((string)($_POST['vendor_contact'] ?? '')), 'email' => trim((string)($_POST['vendor_email'] ?? '')),
        'address' => trim((string)($_POST['vendor_address'] ?? '')), 'gst' => strtoupper(trim((string)($_POST['gst_number'] ?? ''))),
        'account' => preg_replace('/\s+/', '', (string)($_POST['bank_account_no'] ?? '')), 'bank' => trim((string)($_POST['bank_name'] ?? '')),
        'ifsc' => strtoupper(trim((string)($_POST['ifsc_code'] ?? ''))),
    ];
    $inv = trim((string)($_POST['invoice_number'] ?? ''));
    $invDate = (string)($_POST['invoice_date'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $purpose = trim((string)($_POST['purpose'] ?? ''));
    $ay = in_array($_POST['academic_year'] ?? '', $years, true) ? $_POST['academic_year'] : $currentAY;
    $cat = in_array($_POST['category'] ?? '', $categories, true) ? $_POST['category'] : '';

    $err = [];
    if ($vendorName === '') $err[] = 'vendor name';
    if ($inv === '') $err[] = 'invoice number';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $invDate) || $invDate > date('Y-m-d')) $err[] = 'invoice date (not in the future)';
    if ($amount <= 0) $err[] = 'amount';
    if ($purpose === '') $err[] = 'purpose';
    if ($d['ifsc'] !== '' && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $d['ifsc'])) $err[] = 'IFSC code (11 characters, e.g. SBIN0001234)';
    if ($err) {
        $flash('danger', 'Please check: ' . implode(', ', $err) . '.');
        $_SESSION['tp_old'] = $_POST;
        $back(['tab' => 'new']);
    }

    pg_query($con, "BEGIN");
    try {
        // Vendor: reuse the chosen one; a change of bank details makes a new vendor record (old bills keep the old bank)
        $vendorId = null; $note = '';
        $ins = function () use ($con, $vendorName, $d, $me) {
            $r = pg_query_params($con, "INSERT INTO third_party_vendors (vendor_name, contact_person, contact_number, email, address, gst_number, bank_account_no, bank_name, ifsc_code, created_by, usage_count, last_used_date)
                                        VALUES ($1, $2, $2, $3, $4, $5, $6, $7, $8, $9, 1, CURRENT_TIMESTAMP) RETURNING vendor_id",
                [$vendorName, $d['contact'], $d['email'], $d['address'], $d['gst'], $d['account'], $d['bank'], $d['ifsc'], $me]);
            if (!$r) throw new Exception('Could not save the vendor.');
            return (int)pg_fetch_result($r, 0, 0);
        };
        $ex = null;
        if ($selectedVendorId !== '' && ctype_digit($selectedVendorId)) {
            $ex = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM third_party_vendors WHERE vendor_id = $1", [(int)$selectedVendorId])) ?: null;
        } else {
            $ex = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM third_party_vendors WHERE LOWER(vendor_name) = LOWER($1) ORDER BY last_used_date DESC NULLS LAST LIMIT 1", [$vendorName])) ?: null;
            // typed a known name: keep its bank details unless new ones were typed
            if ($ex && $d['account'] === '' && $d['bank'] === '' && $d['ifsc'] === '') {
                $d['account'] = (string)$ex['bank_account_no']; $d['bank'] = (string)$ex['bank_name']; $d['ifsc'] = (string)$ex['ifsc_code'];
            }
        }
        if ($ex) {
            $bankChanged = trim($d['account']) !== trim((string)$ex['bank_account_no']) || trim($d['bank']) !== trim((string)$ex['bank_name']) || strtoupper(trim($d['ifsc'])) !== strtoupper(trim((string)$ex['ifsc_code']));
            if ($bankChanged) {
                $vendorId = $ins();
                $note = ' A new vendor record was made because the bank details changed.';
            } else {
                $vendorId = (int)$ex['vendor_id'];
                // blank fields keep what was saved before
                pg_query_params($con, "UPDATE third_party_vendors SET contact_person = COALESCE(NULLIF($1, ''), contact_person), contact_number = COALESCE(NULLIF($1, ''), contact_number),
                                       email = COALESCE(NULLIF($2, ''), email), address = COALESCE(NULLIF($3, ''), address), gst_number = COALESCE(NULLIF($4, ''), gst_number),
                                       usage_count = COALESCE(usage_count, 0) + 1, last_used_date = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE vendor_id = $5",
                    [$d['contact'], $d['email'], $d['address'], $d['gst'], $vendorId]);
            }
        } else {
            $vendorId = $ins();
            $note = ' New vendor added.';
        }

        // Same bill twice?
        $dup = pg_fetch_assoc(pg_query_params($con, "SELECT p.request_number FROM third_party_payments p JOIN third_party_vendors v ON v.vendor_id = p.vendor_id
                                                    WHERE LOWER(v.vendor_name) = LOWER($1) AND LOWER(TRIM(p.invoice_number)) = LOWER($2) AND COALESCE(p.status, '') <> 'Rejected' LIMIT 1",
            [$vendorName, $inv]));
        if ($dup && empty($_POST['allow_duplicate'])) {
            pg_query($con, "ROLLBACK");
            $flash('warning', 'Invoice ' . $inv . ' from ' . $vendorName . ' was already submitted as ' . $dup['request_number'] . '. If this is a different bill, tick "This is a different bill" and submit again.');
            $_SESSION['tp_old'] = $_POST + ['dup' => 1];
            $back(['tab' => 'new']);
        }

        // Request number VEND/YYYYMM/NNN
        $ym = date('Ym');
        pg_query($con, "LOCK TABLE third_party_payments IN SHARE ROW EXCLUSIVE MODE");
        $n = (int)pg_fetch_result(pg_query_params($con, "SELECT COALESCE(MAX(NULLIF(split_part(request_number, '/', 3), '')::int), 0) FROM third_party_payments WHERE request_number LIKE $1", ['VEND/' . $ym . '/%']), 0, 0);
        $reqNo = sprintf('VEND/%s/%03d', $ym, $n + 1);
        $r = pg_query_params($con, "INSERT INTO third_party_payments (request_number, vendor_id, invoice_number, invoice_date, amount, purpose, academic_year, category, submitted_by, submission_date, status)
                                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, CURRENT_TIMESTAMP, 'Pending') RETURNING id",
            [$reqNo, $vendorId, $inv, $invDate, $amount, $purpose, $ay, $cat, $me]);
        if (!$r) throw new Exception('Could not save the request.');
        $newId = (int)pg_fetch_result($r, 0, 0);
        if (isset($_FILES['bill_document']) && $_FILES['bill_document']['error'] === UPLOAD_ERR_OK) {
            $path = uploadeToDrive($_FILES['bill_document'], $driveFolderId, "third_party_" . str_replace('/', '_', $reqNo) . "_{$newId}_" . time());
            if ($path) pg_query_params($con, "UPDATE third_party_payments SET bill_document_path = $1 WHERE id = $2", [$path, $newId]);
            else $note .= ' The bill could not be uploaded; please send it to the finance team.';
        }
        pg_query($con, "COMMIT");
        $flash('success', 'Request ' . $reqNo . ' submitted for ₹' . number_format($amount, 2) . '.' . $note);
        $back(['tab' => 'mine', 'open' => $reqNo]);
    } catch (Throwable $e) {
        pg_query($con, "ROLLBACK");
        error_log('Third party submit: ' . $e->getMessage());
        $flash('danger', 'Could not submit: ' . $e->getMessage());
        $_SESSION['tp_old'] = $_POST;
        $back(['tab' => 'new']);
    }
}

// ---------- Processing actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['pay', 'reject', 'close', 'reopen'], true)) {
    $keep = array_intersect_key($_POST, array_flip(['academic_year', 'status', 'q']));
    $keep['tab'] = 'process';
    if (!$canProcess) { $flash('danger', 'You do not have access to process payments.'); $back(['tab' => 'mine']); }
    $id = (int)($_POST['payment_id'] ?? 0);
    $row = pg_fetch_assoc(pg_query_params($con, "SELECT id, request_number, status FROM third_party_payments WHERE id = $1", [$id]));
    if (!$row) { $flash('danger', 'Request not found.'); $back($keep); }
    $st = $row['status'] ?: 'Pending';

    if ($action === 'pay') {
        if (!in_array($st, ['Pending', 'Approved'], true)) { $flash('warning', $row['request_number'] . ' is already ' . $st . '.'); $back($keep); }
        $pd = (string)($_POST['payment_date'] ?? '');
        $utr = trim((string)($_POST['transaction_id'] ?? ''));
        $mode = in_array($_POST['payment_mode'] ?? '', $modes, true) ? $_POST['payment_mode'] : '';
        $ps = in_array($_POST['payment_status'] ?? '', ['Success', 'Failed', 'Partial'], true) ? $_POST['payment_status'] : 'Success';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pd) || $pd > date('Y-m-d') || $utr === '' || $mode === '') {
            $flash('danger', 'Please give the payment date (not in the future), the mode and the transaction ID / UTR.');
            $back($keep + ['open' => $row['request_number']]);
        }
        // A failed payment keeps the request open; success or part payment marks it paid (and closed if asked)
        $newSt = $ps === 'Failed' ? 'Pending' : (!empty($_POST['close_now']) ? 'Closed' : 'Paid');
        pg_query($con, "BEGIN");
        try {
            $ok = pg_query_params($con, "UPDATE third_party_payments SET payment_date = $1, transaction_id = $2, payment_mode = $3, bank_reference = $4, payment_status = $5,
                                         status = $6::varchar, closed_date = CASE WHEN $6::varchar = 'Closed' THEN CURRENT_TIMESTAMP ELSE NULL END,
                                         closed_by = CASE WHEN $6::varchar = 'Closed' THEN $7 ELSE NULL END WHERE id = $8",
                [$pd, $utr, $mode, trim((string)($_POST['bank_reference'] ?? '')), $ps, $newSt, $me, $id]);
            if (!$ok) throw new Exception('Could not save the payment.');
            if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] === UPLOAD_ERR_OK) {
                $path = uploadeToDrive($_FILES['payment_proof'], $driveFolderId, "payment_proof_{$id}_" . time());
                if (!$path) throw new Exception('Could not upload the payment proof.');
                pg_query_params($con, "UPDATE third_party_payments SET payment_proof_path = $1 WHERE id = $2", [$path, $id]);
            }
            pg_query($con, "COMMIT");
            $flash($ps === 'Failed' ? 'warning' : 'success', $row['request_number'] . ($ps === 'Failed' ? ': failed payment recorded; the request stays pending.' : ' marked as ' . strtolower($newSt) . '.'));
        } catch (Throwable $e) {
            pg_query($con, "ROLLBACK");
            $flash('danger', $e->getMessage());
        }
        $back($keep);
    }
    if ($action === 'reject') {
        if (!in_array($st, ['Pending', 'Approved'], true)) { $flash('warning', $row['request_number'] . ' is already ' . $st . '.'); $back($keep); }
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($reason === '') { $flash('danger', 'Please give a reason for rejecting.'); $back($keep + ['open' => $row['request_number']]); }
        $ok = $hasReason
            ? pg_query_params($con, "UPDATE third_party_payments SET status = 'Rejected', reject_reason = $1, closed_date = CURRENT_TIMESTAMP, closed_by = $2 WHERE id = $3", [$reason, $me, $id])
            : pg_query_params($con, "UPDATE third_party_payments SET status = 'Rejected', bank_reference = $1, closed_date = CURRENT_TIMESTAMP, closed_by = $2 WHERE id = $3", ['Rejected: ' . $reason, $me, $id]);
        $flash($ok ? 'success' : 'danger', $ok ? $row['request_number'] . ' rejected.' : 'Could not reject.');
        $back($keep);
    }
    if ($action === 'close') {
        if ($st !== 'Paid') { $flash('warning', 'Only a paid request can be closed.'); $back($keep); }
        pg_query_params($con, "UPDATE third_party_payments SET status = 'Closed', closed_date = CURRENT_TIMESTAMP, closed_by = $1 WHERE id = $2", [$me, $id]);
        $flash('success', $row['request_number'] . ' closed.');
        $back($keep);
    }
    if ($action === 'reopen') {
        if ($st !== 'Rejected') { $flash('warning', 'Only a rejected request can be reopened.'); $back($keep); }
        pg_query_params($con, "UPDATE third_party_payments SET status = 'Pending', closed_date = NULL, closed_by = NULL WHERE id = $1", [$id]);
        $flash('success', $row['request_number'] . ' is pending again.');
        $back($keep);
    }
}

// ---------- Filters ----------
$tab = $_GET['tab'] ?? '';
if (!in_array($tab, ['new', 'mine', 'process'], true)) $tab = $canProcess ? 'process' : 'new';
if ($tab === 'process' && !$canProcess) $tab = 'mine';
$fy = in_array($_GET['academic_year'] ?? '', $years, true) ? $_GET['academic_year'] : (($_GET['academic_year'] ?? '') === 'all' ? 'all' : $currentAY);
$fs = in_array($_GET['status'] ?? '', ['Pending', 'Paid', 'Closed', 'Rejected', 'open'], true) ? $_GET['status'] : '';
$fq = trim((string)($_GET['q'] ?? ($_GET['request_number'] ?? ($_GET['vendor_name'] ?? ''))));
$open = (string)($_GET['open'] ?? ($_GET['request_number'] ?? ''));

$load = function (bool $mineOnly) use ($con, $me, $fy, $fs, $fq, $hasReason) {
    $w = [];
    $p = [];
    $ph = function ($v) use (&$p) { $p[] = $v; return '$' . count($p); };
    if ($mineOnly) $w[] = "tp.submitted_by = " . $ph($me);
    if ($fy !== 'all') $w[] = "tp.academic_year = " . $ph($fy);
    if ($fs === 'open') $w[] = "COALESCE(tp.status, 'Pending') IN ('Pending', 'Approved')";
    elseif ($fs === 'Pending') $w[] = "COALESCE(tp.status, 'Pending') IN ('Pending', 'Approved')";
    elseif ($fs !== '') $w[] = "tp.status = " . $ph($fs);
    if ($fq !== '') { $x = $ph('%' . $fq . '%'); $w[] = "(tp.request_number ILIKE $x OR v.vendor_name ILIKE $x OR tp.invoice_number ILIKE $x OR tp.purpose ILIKE $x)"; }
    $sql = "SELECT tp.*, " . ($hasReason ? "tp.reject_reason" : "NULL::text AS reject_reason") . ", v.vendor_name, v.contact_number AS vendor_contact, v.email AS vendor_email, v.address AS vendor_address,
                   v.gst_number, v.bank_account_no, v.bank_name, v.ifsc_code, m.fullname AS submitted_name, c.fullname AS closed_name
            FROM third_party_payments tp
            LEFT JOIN third_party_vendors v ON v.vendor_id = tp.vendor_id
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = tp.submitted_by
            LEFT JOIN rssimyaccount_members c ON c.associatenumber = tp.closed_by"
        . ($w ? " WHERE " . implode(" AND ", $w) : "") . " ORDER BY (COALESCE(tp.status, 'Pending') IN ('Pending', 'Approved')) DESC, tp.submission_date DESC";
    $r = pg_query_params($con, $sql, $p);
    return $r ? (pg_fetch_all($r) ?: []) : [];
};

// ---------- CSV (processors) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'export') {
    if (!$canProcess) $back(['tab' => 'mine']);
    $rows = $load(false);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="third_party_payments_' . ($fy === 'all' ? 'all' : $fy) . '_' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Request Number', 'Vendor Name', 'Vendor Contact', 'Vendor Email', 'Invoice Number', 'Invoice Date', 'Amount (₹)', 'Purpose', 'Academic Year', 'Category',
        'Submitted By', 'Submitted By Name', 'Submission Date', 'Status', 'Payment Date', 'Transaction ID', 'Payment Mode', 'Bank Reference', 'Payment Status',
        'Closed On', 'Closed / Rejected By', 'Reject Reason', 'GST Number', 'Bank Account', 'Bank Name', 'IFSC Code', 'Bill', 'Payment Proof']);
    foreach ($rows as $r) {
        fputcsv($o, [$r['request_number'], $r['vendor_name'], $r['vendor_contact'], $r['vendor_email'], $r['invoice_number'],
            $r['invoice_date'] ? date('d-m-Y', strtotime($r['invoice_date'])) : '', $r['amount'], $r['purpose'], $r['academic_year'], $r['category'],
            $r['submitted_by'], $r['submitted_name'], $r['submission_date'] ? date('d-m-Y H:i', strtotime($r['submission_date'])) : '', $r['status'] ?: 'Pending',
            $r['payment_date'] ? date('d-m-Y', strtotime($r['payment_date'])) : '', $r['transaction_id'], $r['payment_mode'], $r['bank_reference'], $r['payment_status'],
            $r['closed_date'] ? date('d-m-Y H:i', strtotime($r['closed_date'])) : '', $r['closed_name'] ?: $r['closed_by'], $r['reject_reason'],
            $r['gst_number'], $r['bank_account_no'], $r['bank_name'], $r['ifsc_code'], $r['bill_document_path'], $r['payment_proof_path']]);
    }
    fclose($o);
    exit;
}

$mine = $load(true);
$all = $canProcess && $tab === 'process' ? $load(false) : [];

// Counts for the tabs and cards (not affected by the status / search filters)
$cnt = pg_fetch_assoc(pg_query_params($con, "SELECT
        COUNT(*) FILTER (WHERE submitted_by = $1) AS mine,
        COUNT(*) FILTER (WHERE submitted_by = $1 AND COALESCE(status, 'Pending') IN ('Pending', 'Approved')) AS mine_open,
        COUNT(*) FILTER (WHERE COALESCE(status, 'Pending') IN ('Pending', 'Approved')) AS open_n,
        COALESCE(SUM(amount) FILTER (WHERE COALESCE(status, 'Pending') IN ('Pending', 'Approved')), 0) AS open_amt,
        COALESCE(SUM(amount) FILTER (WHERE status IN ('Paid', 'Closed') AND COALESCE(payment_status, 'Success') <> 'Failed'), 0) AS paid_amt,
        COUNT(*) FILTER (WHERE status = 'Paid') AS paid_n,
        COUNT(*) FILTER (WHERE status = 'Closed') AS closed_n,
        COUNT(*) FILTER (WHERE status = 'Rejected') AS rej_n,
        COALESCE(SUM(amount) FILTER (WHERE COALESCE(status, '') <> 'Rejected'), 0) AS sub_amt,
        COALESCE(AVG(payment_date - submission_date::date) FILTER (WHERE payment_date IS NOT NULL), 0) AS avg_days
    FROM third_party_payments WHERE ($2 = 'all' OR academic_year = $2)", [$me, $fy])) ?: [];

$old = $_SESSION['tp_old'] ?? [];
unset($_SESSION['tp_old']);
$msg = $_SESSION['tp_flash'] ?? (isset($_SESSION['success_message']) ? ['success', $_SESSION['success_message']] : null);
unset($_SESSION['tp_flash'], $_SESSION['success_message'], $_SESSION['error_message']);

$money = fn($v) => '₹' . number_format((float)$v, (abs((float)$v - round((float)$v)) > 0.004) ? 2 : 0);
$stTone = fn($s) => ['Pending' => 'wait', 'Approved' => 'info', 'Paid' => 'info', 'Closed' => 'ok', 'Rejected' => 'bad'][$s ?: 'Pending'] ?? 'muted';
$stText = fn($s) => ['Pending' => 'Waiting for payment', 'Approved' => 'Approved', 'Paid' => 'Paid', 'Closed' => 'Closed', 'Rejected' => 'Rejected'][$s ?: 'Pending'] ?? $s;
$o = fn($k, $def = '') => $h($old[$k] ?? $def);
$detail = function ($r) use ($canProcess) {
    $f = fn($d, $t = false) => $d ? date($t ? 'd M Y, h:i A' : 'd M Y', strtotime($d)) : null;
    return [
        'id' => (int)$r['id'], 'no' => $r['request_number'], 'status' => $r['status'] ?: 'Pending', 'amount' => (float)$r['amount'],
        'vendor' => $r['vendor_name'], 'contact' => $r['vendor_contact'], 'email' => $r['vendor_email'], 'address' => $r['vendor_address'], 'gst' => $r['gst_number'],
        'account' => $r['bank_account_no'], 'bank' => $r['bank_name'], 'ifsc' => $r['ifsc_code'],
        'invoice' => $r['invoice_number'], 'invoice_date' => $f($r['invoice_date']), 'purpose' => $r['purpose'], 'category' => $r['category'], 'ay' => $r['academic_year'],
        'by' => trim(($r['submitted_name'] ?: '') . ' (' . $r['submitted_by'] . ')'), 'on' => $f($r['submission_date'], true), 'bill' => $r['bill_document_path'],
        'paid_on' => $f($r['payment_date']), 'utr' => $r['transaction_id'], 'mode' => $r['payment_mode'], 'ref' => $r['bank_reference'], 'pay_status' => $r['payment_status'],
        'proof' => $r['payment_proof_path'], 'closed_on' => $f($r['closed_date'], true), 'closed_by' => $r['closed_name'] ?: $r['closed_by'], 'reason' => $r['reject_reason'],
        'can' => $canProcess,
    ];
};
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .tp-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .tp-tabs { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .tp-tab { display: inline-flex; align-items: center; gap: 7px; border: 1px solid var(--rm-line); background: #fff; border-radius: 10px; padding: 8px 14px; font-weight: 600; font-size: .9rem; color: #374151; text-decoration: none; }
        .tp-tab:hover { color: var(--rm-brand); }
        .tp-tab.on { background: var(--rm-brand); border-color: var(--rm-brand); color: #fff; }
        .tp-tab .n { background: rgba(0, 0, 0, .06); border-radius: 10px; padding: 0 7px; font-size: .75rem; }
        .tp-tab.on .n { background: rgba(255, 255, 255, .22); }

        .tp-form { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 14px; align-items: start; }
        @media (max-width: 991px) { .tp-form { grid-template-columns: 1fr; } }
        .tp-sec { padding: 16px 18px; border-bottom: 1px solid var(--rm-line); }
        .tp-sec:last-child { border-bottom: 0; }
        .tp-sec h6 { font-weight: 700; font-size: .92rem; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; }
        .tp-sec h6 .num { width: 22px; height: 22px; border-radius: 50%; background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-size: .75rem; }
        .tp-sec .form-label { font-size: .8rem; font-weight: 600; margin-bottom: 4px; }
        .tp-sec .req::after { content: ' *'; color: #c2410c; }
        .tp-find { position: relative; }
        .tp-list { position: absolute; left: 0; right: 0; top: 100%; z-index: 20; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; box-shadow: 0 10px 24px rgba(15, 23, 42, .1); margin-top: 4px; max-height: 300px; overflow: auto; display: none; }
        .tp-list button { display: block; width: 100%; text-align: left; border: 0; background: none; padding: 9px 12px; border-bottom: 1px solid #f1f3f7; }
        .tp-list button:hover, .tp-list button.act { background: var(--rm-soft, #f6f8fb); }
        .tp-list .n { font-weight: 600; }
        .tp-list .s { font-size: .76rem; color: var(--rm-sub); }
        .tp-picked { display: none; align-items: center; justify-content: space-between; gap: 10px; background: var(--rm-brand-soft, #eef3fd); border-radius: 10px; padding: 10px 12px; margin-top: 10px; font-size: .86rem; }
        .tp-picked b { color: var(--rm-ink, #1f2937); }
        .tp-bankwarn { display: none; font-size: .8rem; color: #9a6b00; background: #fff6dc; border-radius: 8px; padding: 6px 10px; margin-top: 8px; }
        .tp-help { padding: 16px 18px; font-size: .85rem; }
        .tp-help h6 { font-weight: 700; font-size: .9rem; }
        .tp-steps { list-style: none; padding: 0; margin: 0 0 12px; }
        .tp-steps li { display: flex; gap: 10px; padding: 6px 0; }
        .tp-steps i { color: var(--rm-brand); font-size: 1rem; }
        .tp-help .muted { color: var(--rm-sub); font-size: .8rem; }

        .tp-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .tp-bar form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .tp-bar .form-select, .tp-bar .form-control { width: auto; }
        .tp-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .tp-chip { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 12px; font-size: .8rem; color: #374151; text-decoration: none; background: #fff; }
        .tp-chip.on { background: var(--rm-brand-soft, #eef3fd); border-color: #c9d8f6; color: var(--rm-brand); font-weight: 600; }
        table.tp-t { width: 100%; font-size: .86rem; border-collapse: collapse; }
        table.tp-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 12px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.tp-t td { padding: 10px 12px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        table.tp-t tr.row-open { cursor: pointer; }
        table.tp-t tr.row-open:hover td { background: #fafcff; }
        .tp-t .num { text-align: right; white-space: nowrap; }
        .tp-no { font-weight: 600; color: var(--rm-ink, #1f2937); white-space: nowrap; }
        .tp-sub { font-size: .76rem; color: var(--rm-sub); }
        table.tp-t td.ven { min-width: 200px; }
        table.tp-t td.ven .tp-sub { white-space: nowrap; }
        .tp-purpose { max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        .tp-kv { display: grid; grid-template-columns: 120px minmax(0, 1fr); gap: 6px 12px; font-size: .86rem; }
        .tp-kv .k { color: var(--rm-sub); }
        .tp-kv .v { font-weight: 500; word-break: break-word; }
        .tp-dsec { border-top: 1px solid var(--rm-line); padding-top: 12px; margin-top: 12px; }
        .tp-dsec h6 { font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin-bottom: 8px; }
        .tp-track { display: flex; align-items: center; gap: 0; margin: 4px 0 14px; }
        .tp-track .s { flex: 1; text-align: center; font-size: .72rem; color: #9ca3af; position: relative; }
        .tp-track .s i { display: flex; width: 26px; height: 26px; margin: 0 auto 4px; border-radius: 50%; align-items: center; justify-content: center; background: #f1f3f7; color: #9ca3af; font-size: .85rem; position: relative; z-index: 1; }
        .tp-track .s::before { content: ''; position: absolute; top: 13px; left: -50%; width: 100%; height: 2px; background: #e5e7eb; }
        .tp-track .s:first-child::before { display: none; }
        .tp-track .s.done { color: #1e7a46; }
        .tp-track .s.done i { background: #e3f4ea; color: #1e7a46; }
        .tp-track .s.done::before { background: #9fd5b4; }
        .tp-track .s.bad { color: #b42318; }
        .tp-track .s.bad i { background: #fde8e8; color: #b42318; }
        .tp-act { background: var(--rm-soft, #f6f8fb); border-radius: 12px; padding: 14px; margin-top: 14px; }
        .tp-act .form-label { font-size: .78rem; font-weight: 600; margin-bottom: 3px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Third Party Payments</h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($msg): ?>
                <div class="alert alert-<?= $h($msg[0]) ?> alert-dismissible fade show" role="alert"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
            <?php endif; ?>

            <div class="tp-tabs">
                <a class="tp-tab <?= $tab === 'new' ? 'on' : '' ?>" href="?tab=new"><i class="bi bi-plus-circle"></i> New request</a>
                <a class="tp-tab <?= $tab === 'mine' ? 'on' : '' ?>" href="?tab=mine"><i class="bi bi-person-lines-fill"></i> My requests<?php if (!empty($cnt['mine_open'])): ?><span class="n"><?= (int)$cnt['mine_open'] ?> open</span><?php endif; ?></a>
                <?php if ($canProcess): ?>
                    <a class="tp-tab <?= $tab === 'process' ? 'on' : '' ?>" href="?tab=process&status=open"><i class="bi bi-bank"></i> Process payments<?php if (!empty($cnt['open_n'])): ?><span class="n"><?= (int)$cnt['open_n'] ?> to pay</span><?php endif; ?></a>
                <?php endif; ?>
            </div>

            <?php if ($tab === 'new'): ?>
                <form method="post" enctype="multipart/form-data" id="tpForm" class="tp-form" autocomplete="off">
                    <input type="hidden" name="action" value="submit">
                    <input type="hidden" name="selected_vendor_id" id="vendorId" value="<?= $o('selected_vendor_id') ?>">
                    <div class="tp-card">
                        <div class="tp-sec">
                            <h6><span class="num">1</span> Vendor</h6>
                            <div class="tp-find">
                                <label class="form-label req" for="vendor_name">Vendor name</label>
                                <input type="text" class="form-control" id="vendor_name" name="vendor_name" required placeholder="Start typing – pick a saved vendor or type a new name" value="<?= $o('vendor_name') ?>">
                                <div class="tp-list" id="vendorList"></div>
                            </div>
                            <div class="tp-picked" id="vendorPicked"><span><i class="bi bi-check-circle-fill text-success"></i> Saved vendor <b id="pickedName"></b> <span class="tp-sub" id="pickedUse"></span></span><button type="button" class="btn btn-light btn-sm" id="vendorClear">Change</button></div>
                            <div class="row g-2 mt-1">
                                <div class="col-md-4"><label class="form-label" for="vendor_contact">Phone</label><input type="text" class="form-control" id="vendor_contact" name="vendor_contact" inputmode="tel" maxlength="20" value="<?= $o('vendor_contact') ?>"></div>
                                <div class="col-md-4"><label class="form-label" for="vendor_email">Email</label><input type="email" class="form-control" id="vendor_email" name="vendor_email" value="<?= $o('vendor_email') ?>"></div>
                                <div class="col-md-4"><label class="form-label" for="gst_number">GST number</label><input type="text" class="form-control text-uppercase" id="gst_number" name="gst_number" maxlength="15" value="<?= $o('gst_number') ?>"></div>
                                <div class="col-12"><label class="form-label" for="vendor_address">Address</label><input type="text" class="form-control" id="vendor_address" name="vendor_address" value="<?= $o('vendor_address') ?>"></div>
                            </div>
                            <div class="row g-2 mt-1">
                                <div class="col-md-4"><label class="form-label" for="bank_account_no">Bank account number</label><input type="text" class="form-control" id="bank_account_no" name="bank_account_no" inputmode="numeric" maxlength="20" value="<?= $o('bank_account_no') ?>"></div>
                                <div class="col-md-4"><label class="form-label" for="bank_name">Bank name</label><input type="text" class="form-control" id="bank_name" name="bank_name" value="<?= $o('bank_name') ?>"></div>
                                <div class="col-md-4"><label class="form-label" for="ifsc_code">IFSC</label><input type="text" class="form-control text-uppercase" id="ifsc_code" name="ifsc_code" maxlength="11" pattern="[A-Za-z]{4}0[A-Za-z0-9]{6}" title="11 characters, e.g. SBIN0001234" value="<?= $o('ifsc_code') ?>"></div>
                            </div>
                            <div class="tp-bankwarn" id="bankWarn"><i class="bi bi-exclamation-triangle"></i> Bank details differ from the saved vendor. A new vendor record will be made with these details; earlier bills keep the old ones.</div>
                        </div>
                        <div class="tp-sec">
                            <h6><span class="num">2</span> Bill</h6>
                            <div class="row g-2">
                                <div class="col-md-4"><label class="form-label req" for="invoice_number">Invoice number</label><input type="text" class="form-control" id="invoice_number" name="invoice_number" required value="<?= $o('invoice_number') ?>"></div>
                                <div class="col-md-4"><label class="form-label req" for="invoice_date">Invoice date</label><input type="date" class="form-control" id="invoice_date" name="invoice_date" required max="<?= date('Y-m-d') ?>" value="<?= $o('invoice_date') ?>"></div>
                                <div class="col-md-4"><label class="form-label req" for="amount">Amount</label>
                                    <div class="input-group"><span class="input-group-text">₹</span><input type="number" class="form-control" id="amount" name="amount" step="0.01" min="0.01" required value="<?= $o('amount') ?>"></div>
                                    <div class="tp-sub mt-1" id="amountWords"></div>
                                </div>
                                <div class="col-md-4"><label class="form-label req" for="academic_year">Academic year</label>
                                    <select class="form-select" id="academic_year" name="academic_year" required>
                                        <?php foreach (array_slice($years, 0, 3) as $y): ?><option value="<?= $y ?>" <?= ($old['academic_year'] ?? $currentAY) === $y ? 'selected' : '' ?>><?= $y ?><?= $y === $currentAY ? ' (current)' : '' ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-8"><label class="form-label" for="category">Category</label>
                                    <div class="d-flex flex-wrap gap-2" id="catPick">
                                        <?php foreach ($categories as $c): ?>
                                            <input type="radio" class="btn-check" name="category" id="cat<?= $c ?>" value="<?= $c ?>" <?= ($old['category'] ?? '') === $c ? 'checked' : '' ?>>
                                            <label class="btn btn-outline-primary btn-sm" for="cat<?= $c ?>"><?= $c ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="col-12"><label class="form-label req" for="purpose">What is this for?</label><textarea class="form-control" id="purpose" name="purpose" rows="2" required placeholder="e.g. Notebooks and chart paper for December classes"><?= $o('purpose') ?></textarea></div>
                            </div>
                        </div>
                        <div class="tp-sec">
                            <h6><span class="num">3</span> Attach the bill and submit</h6>
                            <input type="file" class="form-control" id="bill_document" name="bill_document" accept=".pdf,.jpg,.jpeg,.png" onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this)">
                            <div class="tp-sub mt-1">PDF, JPG or PNG, up to 5 MB. Photos are made smaller automatically.</div>
                            <?php if (!empty($old['dup'])): ?>
                                <label class="form-check mt-3"><input type="checkbox" class="form-check-input" name="allow_duplicate" value="1"> This is a different bill with the same invoice number</label>
                            <?php endif; ?>
                            <div class="d-flex gap-2 mt-3">
                                <button type="submit" class="btn btn-primary" id="tpSubmit"><i class="bi bi-send"></i> Submit request</button>
                                <button type="reset" class="btn btn-light" id="tpReset">Clear</button>
                            </div>
                        </div>
                    </div>
                    <aside class="tp-card tp-help">
                        <h6>How it works</h6>
                        <ul class="tp-steps">
                            <li><i class="bi bi-1-circle"></i><span>You submit the vendor's bill here.</span></li>
                            <li><i class="bi bi-2-circle"></i><span>The finance team pays the vendor and adds the transaction ID.</span></li>
                            <li><i class="bi bi-3-circle"></i><span>The request is closed. You can follow it under <b>My requests</b>.</span></li>
                        </ul>
                        <div class="muted">Saved vendors fill in their details for you. If the vendor changed bank account, type the new details – a new vendor record is made so older bills keep the old account.</div>
                    </aside>
                </form>

            <?php else:
                $list = $tab === 'process' ? $all : $mine;
                $base = ['tab' => $tab, 'academic_year' => $fy, 'q' => $fq]; ?>
                <?php if ($tab === 'process'): ?>
                    <div class="rm-stats mb-3">
                        <div class="rm-stat hl"><i class="bi bi-hourglass-split"></i>
                            <div class="k">Waiting for payment</div>
                            <div class="v"><?= $money($cnt['open_amt'] ?? 0) ?></div>
                            <div class="n"><?= (int)($cnt['open_n'] ?? 0) ?> request<?= (int)($cnt['open_n'] ?? 0) === 1 ? '' : 's' ?></div>
                        </div>
                        <div class="rm-stat"><i class="bi bi-check2-circle"></i>
                            <div class="k">Paid</div>
                            <div class="v"><?= $money($cnt['paid_amt'] ?? 0) ?></div>
                            <div class="n"><?= (int)($cnt['paid_n'] ?? 0) ?> to close · <?= (int)($cnt['closed_n'] ?? 0) ?> closed</div>
                        </div>
                        <div class="rm-stat"><i class="bi bi-receipt"></i>
                            <div class="k">Submitted</div>
                            <div class="v"><?= $money($cnt['sub_amt'] ?? 0) ?></div>
                            <div class="n"><?= $fy === 'all' ? 'all years' : $h($fy) ?> · <?= (int)($cnt['rej_n'] ?? 0) ?> rejected</div>
                        </div>
                        <div class="rm-stat"><i class="bi bi-stopwatch"></i>
                            <div class="k">Average time to pay</div>
                            <div class="v"><?= round((float)($cnt['avg_days'] ?? 0)) ?> <small class="text-muted fw-normal" style="font-size:.9rem">days</small></div>
                            <div class="n">from submission to payment</div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="tp-card">
                    <div class="tp-bar">
                        <div class="tp-chips">
                            <?php foreach (['' => 'All', 'open' => $tab === 'process' ? 'To pay' : 'Open', 'Paid' => 'Paid', 'Closed' => 'Closed', 'Rejected' => 'Rejected'] as $k => $v): ?>
                                <a class="tp-chip <?= $fs === $k || ($k === 'open' && $fs === 'Pending') ? 'on' : '' ?>" href="?<?= $h(http_build_query($base + ['status' => $k])) ?>"><?= $v ?></a>
                            <?php endforeach; ?>
                        </div>
                        <form method="get">
                            <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                            <input type="hidden" name="status" value="<?= $h($fs) ?>">
                            <select name="academic_year" class="form-select form-select-sm" onchange="this.form.submit()">
                                <?php foreach ($years as $y): ?><option value="<?= $y ?>" <?= $fy === $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                                <option value="all" <?= $fy === 'all' ? 'selected' : '' ?>>All years</option>
                            </select>
                            <input type="search" name="q" class="form-control form-control-sm" placeholder="Request no., vendor, invoice" value="<?= $h($fq) ?>" style="min-width:220px">
                            <button class="btn btn-light btn-sm" type="submit"><i class="bi bi-search"></i></button>
                        </form>
                        <?php if ($tab === 'process'): ?>
                            <form method="post">
                                <input type="hidden" name="action" value="export">
                                <button class="btn btn-light btn-sm" type="submit" formaction="?<?= $h(http_build_query($base + ['status' => $fs])) ?>"><i class="bi bi-download"></i> CSV</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if (!$list): ?>
                        <div class="rm-empty py-5"><i class="bi bi-inbox"></i><?= $tab === 'mine' ? 'You have no requests here.' : 'No requests here.' ?><?php if ($tab === 'mine'): ?> <a href="?tab=new">Submit a bill</a><?php endif; ?></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="tp-t">
                                <thead>
                                    <tr>
                                        <th>Request</th>
                                        <th>Vendor</th>
                                        <th>For</th>
                                        <th class="num">Amount</th>
                                        <?php if ($tab === 'process'): ?><th>Submitted by</th><?php endif; ?>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($list as $r):
                                        $s = $r['status'] ?: 'Pending';
                                        $d = $detail($r);
                                        $age = (int)floor((time() - strtotime($r['submission_date'])) / 86400); ?>
                                        <tr class="row-open" data-d="<?= $h(json_encode($d)) ?>" data-no="<?= $h($r['request_number']) ?>">
                                            <td>
                                                <div class="tp-no"><?= $h($r['request_number']) ?></div>
                                                <div class="tp-sub"><?= date('d M Y', strtotime($r['submission_date'])) ?></div>
                                            </td>
                                            <td class="ven">
                                                <div class="fw-semibold"><?= $h($r['vendor_name']) ?></div>
                                                <div class="tp-sub">Invoice <?= $h($r['invoice_number']) ?><?= $r['invoice_date'] ? ' · ' . date('d M Y', strtotime($r['invoice_date'])) : '' ?></div>
                                            </td>
                                            <td>
                                                <div class="tp-purpose" title="<?= $h($r['purpose']) ?>"><?= $h($r['purpose']) ?></div>
                                                <div class="tp-sub"><?= $h($r['category'] ?: '–') ?><?= $r['bill_document_path'] ? ' · <i class="bi bi-paperclip"></i> bill' : ' · <span style="color:#b45309">no bill attached</span>' ?></div>
                                            </td>
                                            <td class="num fw-semibold"><?= $money($r['amount']) ?></td>
                                            <?php if ($tab === 'process'): ?><td><div><?= $h($r['submitted_name'] ?: $r['submitted_by']) ?></div><div class="tp-sub"><?= $h($r['submitted_by']) ?></div></td><?php endif; ?>
                                            <td>
                                                <span class="rm-pill <?= $stTone($s) ?>"><?= $h($stText($s)) ?></span>
                                                <div class="tp-sub mt-1"><?php
                                                    if (in_array($s, ['Pending', 'Approved'], true)) echo $age <= 0 ? 'today' : $age . ' day' . ($age === 1 ? '' : 's') . ' waiting' . ($r['payment_status'] === 'Failed' ? ' · last payment failed' : '');
                                                    elseif ($r['payment_date']) echo 'paid ' . date('d M', strtotime($r['payment_date'])) . ($r['payment_mode'] ? ' · ' . $h($r['payment_mode']) : '');
                                                    elseif ($s === 'Rejected' && $r['closed_date']) echo date('d M', strtotime($r['closed_date']));
                                                ?></div>
                                            </td>
                                            <td class="text-end" style="white-space:nowrap">
                                                <?php if ($tab === 'process' && in_array($s, ['Pending', 'Approved'], true)): ?>
                                                    <button type="button" class="btn btn-primary btn-sm js-pay">Record payment</button>
                                                <?php elseif ($tab === 'process' && $s === 'Paid'): ?>
                                                    <button type="button" class="btn btn-light btn-sm js-open">Close</button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-light btn-sm js-open">View</button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Request details -->
    <div class="modal fade" id="reqModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><span id="rmNo"></span> <span class="rm-pill" id="rmSt"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="rmBody"></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/image-compressor-100kb.js"></script>
    <script>
        (function() {
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const inr = n => '₹' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
            const KEEP = <?= json_encode(['academic_year' => $fy, 'status' => $fs, 'q' => $fq]) ?>;
            const MODES = <?= json_encode($modes) ?>;
            const TODAY = '<?= date('Y-m-d') ?>';
            const TONE = { Pending: 'wait', Approved: 'info', Paid: 'info', Closed: 'ok', Rejected: 'bad' };
            const TEXT = { Pending: 'Waiting for payment', Approved: 'Approved', Paid: 'Paid', Closed: 'Closed', Rejected: 'Rejected' };

            // ---------- New request: vendor type-ahead ----------
            const form = document.getElementById('tpForm');
            if (form) {
                const name = document.getElementById('vendor_name'), list = document.getElementById('vendorList'), vid = document.getElementById('vendorId');
                const picked = document.getElementById('vendorPicked'), warn = document.getElementById('bankWarn');
                const F = { contact: 'vendor_contact', email: 'vendor_email', address: 'vendor_address', gst: 'gst_number', account: 'bank_account_no', bank: 'bank_name', ifsc: 'ifsc_code' };
                let chosen = null, timer = null, items = [], act = -1;
                const setVendor = v => {
                    chosen = v; vid.value = v ? v.id : '';
                    if (v) { name.value = v.name; Object.entries(F).forEach(([k, id]) => document.getElementById(id).value = v[k] || ''); }
                    picked.style.display = v ? 'flex' : 'none';
                    if (v) { document.getElementById('pickedName').textContent = v.name; document.getElementById('pickedUse').textContent = v.used ? '· used ' + v.used + ' time' + (v.used === 1 ? '' : 's') + (v.last ? ', last ' + v.last : '') : ''; }
                    checkBank();
                };
                const checkBank = () => {
                    const diff = chosen && ['account', 'bank', 'ifsc'].some(k => (document.getElementById(F[k]).value || '').trim().toUpperCase() !== (chosen[k] || '').trim().toUpperCase());
                    warn.style.display = diff ? 'block' : 'none';
                };
                ['bank_account_no', 'bank_name', 'ifsc_code'].forEach(id => document.getElementById(id).addEventListener('input', checkBank));
                const render = () => {
                    if (!items.length) { list.innerHTML = '<div class="p-3 tp-sub">No saved vendor with this name – a new vendor will be added.</div>'; list.style.display = 'block'; return; }
                    list.innerHTML = items.map((v, i) => `<button type="button" data-i="${i}" class="${i === act ? 'act' : ''}"><div class="n">${esc(v.name)}</div><div class="s">${[v.contact, v.bank && (v.bank + (v.account ? ' ••••' + String(v.account).slice(-4) : '')), v.gst && 'GST ' + v.gst].filter(Boolean).map(esc).join(' · ') || 'No details saved'}</div></button>`).join('');
                    list.style.display = 'block';
                };
                name.addEventListener('input', () => {
                    if (chosen && name.value !== chosen.name) { chosen = null; vid.value = ''; picked.style.display = 'none'; warn.style.display = 'none'; }
                    clearTimeout(timer);
                    const q = name.value.trim();
                    if (q.length < 2) { list.style.display = 'none'; return; }
                    timer = setTimeout(() => fetch('?ajax=vendors&q=' + encodeURIComponent(q)).then(r => r.json()).then(d => { items = d; act = -1; render(); }).catch(() => {}), 250);
                });
                name.addEventListener('keydown', e => {
                    if (list.style.display !== 'block' || !items.length) return;
                    if (e.key === 'ArrowDown') { act = Math.min(items.length - 1, act + 1); render(); e.preventDefault(); }
                    if (e.key === 'ArrowUp') { act = Math.max(0, act - 1); render(); e.preventDefault(); }
                    if (e.key === 'Enter' && act >= 0) { setVendor(items[act]); list.style.display = 'none'; e.preventDefault(); }
                    if (e.key === 'Escape') list.style.display = 'none';
                });
                list.addEventListener('mousedown', e => { const b = e.target.closest('button[data-i]'); if (!b) return; e.preventDefault(); setVendor(items[+b.dataset.i]); list.style.display = 'none'; });
                name.addEventListener('blur', () => setTimeout(() => list.style.display = 'none', 150));
                document.getElementById('vendorClear').addEventListener('click', () => { setVendor(null); name.value = ''; Object.values(F).forEach(id => document.getElementById(id).value = ''); name.focus(); });
                document.getElementById('tpReset').addEventListener('click', () => setTimeout(() => setVendor(null), 0));
                if (vid.value && name.value) { picked.style.display = 'flex'; document.getElementById('pickedName').textContent = name.value; }

                // Amount in words (Indian system)
                const words = n => {
                    const a = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
                    const b = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
                    const two = x => x < 20 ? a[x] : b[Math.floor(x / 10)] + (x % 10 ? '-' + a[x % 10] : '');
                    const three = x => (x >= 100 ? a[Math.floor(x / 100)] + ' hundred' + (x % 100 ? ' ' : '') : '') + (x % 100 ? two(x % 100) : '');
                    if (!n) return '';
                    const parts = [];
                    const cr = Math.floor(n / 1e7); n %= 1e7; const lk = Math.floor(n / 1e5); n %= 1e5; const th = Math.floor(n / 1e3); n %= 1e3;
                    if (cr) parts.push(three(cr) + ' crore'); if (lk) parts.push(two(lk) + ' lakh'); if (th) parts.push(two(th) + ' thousand'); if (n) parts.push(three(n));
                    return parts.join(' ');
                };
                const amt = document.getElementById('amount'), aw = document.getElementById('amountWords');
                const showWords = () => { const v = Math.floor(parseFloat(amt.value) || 0); aw.textContent = v ? 'Rupees ' + words(v) + ' only' : ''; };
                amt.addEventListener('input', showWords); showWords();
                form.addEventListener('submit', () => { const b = document.getElementById('tpSubmit'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Submitting…'; });
            }

            // ---------- Request details / processing ----------
            const modalEl = document.getElementById('reqModal');
            const modal = new bootstrap.Modal(modalEl);
            const kv = rows => '<div class="tp-kv">' + rows.filter(r => r[1] !== null && r[1] !== undefined && r[1] !== '').map(r => `<span class="k">${esc(r[0])}</span><span class="v">${r[2] ? r[1] : esc(r[1])}</span>`).join('') + '</div>';
            const link = (u, t) => u ? `<a href="${esc(u)}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> ${t}</a>` : null;
            const hidden = (o) => Object.entries(Object.assign({}, KEEP, o)).map(([k, v]) => `<input type="hidden" name="${esc(k)}" value="${esc(v)}">`).join('');
            function track(d) {
                const st = d.status, rej = st === 'Rejected';
                const steps = [['Submitted', 'bi-send', true], rej ? ['Rejected', 'bi-x-lg', true, 'bad'] : ['Paid', 'bi-cash-coin', ['Paid', 'Closed'].includes(st)], rej ? null : ['Closed', 'bi-check2-all', st === 'Closed']].filter(Boolean);
                return '<div class="tp-track">' + steps.map(s => `<div class="s ${s[3] || (s[2] ? 'done' : '')}"><i class="bi ${s[1]}"></i>${s[0]}</div>`).join('') + '</div>';
            }
            function open(d, focus) {
                document.getElementById('rmNo').textContent = d.no;
                const st = document.getElementById('rmSt');
                st.className = 'rm-pill ' + (TONE[d.status] || 'muted'); st.textContent = TEXT[d.status] || d.status;
                let html = track(d);
                html += '<div class="row g-3"><div class="col-md-6"><h6 class="tp-sub text-uppercase fw-bold" style="letter-spacing:.05em">Bill</h6>' + kv([
                    ['Amount', '<b style="font-size:1.05rem">' + inr(d.amount) + '</b>', 1], ['Invoice', d.invoice], ['Invoice date', d.invoice_date], ['For', d.purpose], ['Category', d.category], ['Academic year', d.ay],
                    ['Submitted by', d.by], ['Submitted on', d.on], ['Bill', link(d.bill, 'Open the bill') || '<span style="color:#b45309">not attached</span>', 1]
                ]) + '</div><div class="col-md-6"><h6 class="tp-sub text-uppercase fw-bold" style="letter-spacing:.05em">Vendor</h6>' + kv([
                    ['Name', d.vendor], ['Phone', d.contact], ['Email', d.email], ['Address', d.address], ['GST', d.gst],
                    ['Account', d.account ? '<span class="font-monospace">' + esc(d.account) + '</span>' : null, 1], ['Bank', d.bank], ['IFSC', d.ifsc ? '<span class="font-monospace">' + esc(d.ifsc) + '</span>' : null, 1]
                ]) + '</div></div>';
                if (d.utr || d.paid_on) html += '<div class="tp-dsec"><h6>Payment</h6>' + kv([['Paid on', d.paid_on], ['Mode', d.mode], ['Transaction ID', d.utr], ['Bank reference', d.ref], ['Result', d.pay_status], ['Proof', link(d.proof, 'Open the proof'), 1], ['Closed', d.closed_on ? d.closed_on + (d.closed_by ? ' by ' + d.closed_by : '') : null]]) + '</div>';
                if (d.status === 'Rejected') html += '<div class="tp-dsec"><h6>Rejected</h6>' + kv([['Reason', d.reason || (d.ref && d.ref.startsWith('Rejected: ') ? d.ref.slice(10) : '–')], ['On', d.closed_on ? d.closed_on + (d.closed_by ? ' by ' + d.closed_by : '') : null]]) + '</div>';

                if (d.can && ['Pending', 'Approved'].includes(d.status)) {
                    html += `<div class="tp-act" id="payBox"><div class="fw-bold mb-2"><i class="bi bi-cash-coin"></i> Record the payment</div>
                        <form method="post" enctype="multipart/form-data">${hidden({ action: 'pay', payment_id: d.id, tab: 'process' })}
                        <div class="row g-2">
                            <div class="col-md-4"><label class="form-label">Paid on</label><input type="date" name="payment_date" class="form-control form-control-sm" value="${TODAY}" max="${TODAY}" required></div>
                            <div class="col-md-4"><label class="form-label">Mode</label><select name="payment_mode" class="form-select form-select-sm" required>${MODES.map(m => `<option ${m === 'NEFT' ? 'selected' : ''}>${m}</option>`).join('')}</select></div>
                            <div class="col-md-4"><label class="form-label">Result</label><select name="payment_status" class="form-select form-select-sm"><option value="Success">Successful</option><option value="Partial">Part paid</option><option value="Failed">Failed</option></select></div>
                            <div class="col-md-6"><label class="form-label">Transaction ID / UTR</label><input type="text" name="transaction_id" class="form-control form-control-sm" required></div>
                            <div class="col-md-6"><label class="form-label">Bank reference <span class="tp-sub">(optional)</span></label><input type="text" name="bank_reference" class="form-control form-control-sm"></div>
                            <div class="col-md-8"><label class="form-label">Payment proof <span class="tp-sub">(optional)</span></label><input type="file" name="payment_proof" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png" onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this)"></div>
                            <div class="col-md-4 d-flex align-items-end"><label class="form-check m-0"><input type="checkbox" class="form-check-input" name="close_now" value="1" checked> Close it now</label></div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2">
                            <button type="button" class="btn btn-link text-danger p-0" id="toReject">Reject this request instead</button>
                            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-check2"></i> Save payment</button>
                        </div></form></div>
                        <div class="tp-act" id="rejBox" style="display:none;background:#fdf2f2"><div class="fw-bold mb-2 text-danger"><i class="bi bi-x-octagon"></i> Reject</div>
                        <form method="post">${hidden({ action: 'reject', payment_id: d.id, tab: 'process' })}
                        <label class="form-label">Reason (the submitter will see this)</label><textarea name="reason" class="form-control form-control-sm" rows="2" required></textarea>
                        <div class="d-flex justify-content-between mt-2"><button type="button" class="btn btn-link p-0" id="toPay">Back to payment</button><button class="btn btn-danger btn-sm" type="submit">Reject request</button></div></form></div>`;
                } else if (d.can && d.status === 'Paid') {
                    html += `<div class="tp-act d-flex justify-content-between align-items-center flex-wrap gap-2"><span>Payment recorded. Close the request when everything is settled.</span>
                        <form method="post">${hidden({ action: 'close', payment_id: d.id, tab: 'process' })}<button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-check2-all"></i> Close request</button></form></div>`;
                } else if (d.can && d.status === 'Rejected') {
                    html += `<div class="tp-act d-flex justify-content-between align-items-center flex-wrap gap-2"><span>Rejected by mistake?</span>
                        <form method="post">${hidden({ action: 'reopen', payment_id: d.id, tab: 'process' })}<button class="btn btn-light btn-sm" type="submit">Make it pending again</button></form></div>`;
                }
                document.getElementById('rmBody').innerHTML = html;
                const tr = document.getElementById('toReject'), tp = document.getElementById('toPay');
                if (tr) tr.onclick = () => { document.getElementById('payBox').style.display = 'none'; document.getElementById('rejBox').style.display = ''; };
                if (tp) tp.onclick = () => { document.getElementById('payBox').style.display = ''; document.getElementById('rejBox').style.display = 'none'; };
                modal.show();
                if (focus) setTimeout(() => { const i = modalEl.querySelector('input[name=transaction_id]'); if (i) i.focus(); }, 350);
            }
            document.querySelectorAll('tr.row-open').forEach(tr => tr.addEventListener('click', e => {
                if (e.target.closest('a')) return;
                open(JSON.parse(tr.dataset.d), !!e.target.closest('.js-pay'));
            }));
            const want = <?= json_encode($open) ?>;
            if (want) { const tr = [...document.querySelectorAll('tr.row-open')].find(t => t.dataset.no === want); if (tr) open(JSON.parse(tr.dataset.d)); }
        })();
    </script>
</body>

</html>
