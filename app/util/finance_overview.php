<?php
/*
 * Finance overview – one place for money in, money out, dues and the bank run rate.
 * Used by rssi-member/finance_overview.php (page) and rssi-member/finance_api.php (dues, bank balances, settings, CSV downloads).
 * Needs migrations/finance_overview.sql for bank balances and settings; everything else is read from the existing tables.
 *
 * What is counted (all amounts in rupees):
 *   Money in
 *     Donations        donation_paymentdata, status Approved, currency INR, on the bank receipt date (else the donation date).
 *                      Approved donations in other currencies are listed but not added to the totals.
 *     Fees             fee_payments, on the collection date, except payments made by e-Mart orders (shown under e-Mart).
 *     Cash flow        cashflow_transactions of type earning, on the transaction date.
 *     e-Mart           when an order is paid (cash or online), process_order.php writes its cash-flow items to Cash flow
 *                      (one earning per item, "eMart Purchase …") and the rest to fee_payments, linked by emart_orders.payment_id.
 *                      e-Mart here = those linked fee payments, on the collection date. They are taken out of Fees, and the
 *                      cash-flow items stay in Cash flow in, so nothing is counted twice. Free orders bring no money.
 *   Money out
 *     Salary           payslip_entry: earnings − deductions (net pay). A payslip counts on the last day of its month,
 *                      since the portal does not record the day salary is paid.
 *     Third party      third_party_payments, status Paid or Closed and payment not Failed, on the payment date.
 *     Reimbursement    claim, status Claim settled, approved amount, on the transfer date.
 *     Cash flow        cashflow_transactions of type expense, on the transaction date.
 *   Cash flow categories chosen in the settings are listed but left out of the totals (they are already counted
 *   in another source, e.g. a "Fees" category).
 *
 * Dues (as things stand today): fees students still owe (same calculation as Fee collection, util/fee_ledger.php),
 * donations waiting for review; approved reimbursements not yet paid, claims still under review, third-party
 * requests waiting for payment.
 */

const FO_SOURCES = [
    'donation'      => ['label' => 'Donations',      'kind' => 'in',  'icon' => 'bi-heart'],
    'fees'          => ['label' => 'Fees',           'kind' => 'in',  'icon' => 'bi-mortarboard'],
    'cashflow_in'   => ['label' => 'Cash flow in',   'kind' => 'in',  'icon' => 'bi-box-arrow-in-down'],
    'emart'         => ['label' => 'e-Mart',         'kind' => 'in',  'icon' => 'bi-shop'],
    'salary'        => ['label' => 'Salary',         'kind' => 'out', 'icon' => 'bi-wallet2'],
    'thirdparty'    => ['label' => 'Third party',    'kind' => 'out', 'icon' => 'bi-building'],
    'reimbursement' => ['label' => 'Reimbursement',  'kind' => 'out', 'icon' => 'bi-receipt'],
    'cashflow_out'  => ['label' => 'Cash flow out',  'kind' => 'out', 'icon' => 'bi-box-arrow-up'],
];

function fo_q($con, string $sql, array $p = []): ?array
{
    $r = @pg_query_params($con, $sql, $p);
    if (!$r) {
        $msg = '[finance] ' . pg_last_error($con);
        if (function_exists('el_add')) el_add('warning', $msg); else error_log($msg);
        return null;
    }
    return pg_fetch_all($r) ?: [];
}

function fo_ready($con): bool
{
    $r = fo_q($con, "SELECT to_regclass('public.finance_bank_balances') IS NOT NULL AND to_regclass('public.finance_settings') IS NOT NULL AS ok");
    return $r && $r[0]['ok'] === 't';
}

function fo_settings($con): array
{
    $s = ['excluded' => [], 'include_emart' => false, 'updated_by' => null, 'updated_at' => null];
    if (!fo_ready($con)) return $s;
    $r = fo_q($con, "SELECT array_to_json(excluded_cashflow_categories) AS ex, include_emart, updated_by, updated_at FROM finance_settings WHERE id = 1");
    if ($r && $r[0]) {
        $s['excluded'] = json_decode($r[0]['ex'] ?? '[]', true) ?: [];
        $s['include_emart'] = $r[0]['include_emart'] === 't';
        $s['updated_by'] = $r[0]['updated_by'];
        $s['updated_at'] = $r[0]['updated_at'];
    }
    return $s;
}

/** Cash flow categories as [name, type]. */
function fo_cashflow_categories($con): array
{
    return fo_q($con, "SELECT name, type FROM cashflow_categories ORDER BY type, name") ?? [];
}

/** Start and end of an academic year 'YYYY-YYYY' (academic_sessions if set, else 1 April – 31 March). */
function fo_ay_bounds($con, string $ay): array
{
    $y = (int)substr($ay, 0, 4);
    $r = fo_q($con, "SELECT starts_on, ends_on FROM academic_sessions WHERE academic_year = $1", [$ay]);
    if ($r && $r[0]) return [$r[0]['starts_on'], $r[0]['ends_on']];
    return [sprintf('%04d-04-01', $y), sprintf('%04d-03-31', $y + 1)];
}

function fo_ay_of(string $date): string
{
    $y = (int)substr($date, 0, 4); $m = (int)substr($date, 5, 2);
    return $m >= 4 ? $y . '-' . ($y + 1) : ($y - 1) . '-' . $y;
}

/**
 * The period asked for: ['mode', 'from', 'to', 'label', 'ym', 'ay'] from GET-like input.
 * mode = month (ym=YYYY-MM), range (from, to), ay (ay=YYYY-YYYY). Defaults to this month.
 */
function fo_period($con, array $g): array
{
    $today = date('Y-m-d');
    $isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);
    $mode = in_array($g['mode'] ?? '', ['month', 'range', 'ay'], true) ? $g['mode'] : 'month';
    $p = ['mode' => $mode, 'ym' => date('Y-m'), 'ay' => fo_ay_of($today)];
    if ($mode === 'range' && $isDate($g['from'] ?? '') && $isDate($g['to'] ?? '')) {
        [$f, $t] = [$g['from'], $g['to']];
        if ($f > $t) [$f, $t] = [$t, $f];
        $p += ['from' => $f, 'to' => $t, 'label' => date('j M Y', strtotime($f)) . ' – ' . date('j M Y', strtotime($t))];
    } elseif ($mode === 'ay' && preg_match('/^(\d{4})-(\d{4})$/', $g['ay'] ?? '', $m) && (int)$m[2] === (int)$m[1] + 1) {
        [$f, $t] = fo_ay_bounds($con, $g['ay']);
        $p['ay'] = $g['ay'];
        $p += ['from' => $f, 'to' => $t, 'label' => 'Academic year ' . $g['ay']];
    } else {
        $ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $g['ym'] ?? '') ? $g['ym'] : date('Y-m');
        $p['mode'] = 'month'; $p['ym'] = $ym;
        $p += ['from' => $ym . '-01', 'to' => date('Y-m-t', strtotime($ym . '-01')), 'label' => date('F Y', strtotime($ym . '-01'))];
    }
    return $p;
}

/** Absolute address of this portal, for links in downloads. */
function fo_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'login.rssi.in'));
    return ($https ? 'https://' : 'http://') . $host;
}

/** Links found in a claim item's documents (JSON list of {link, ...} or of strings). */
function fo_doc_links($json): array
{
    $v = is_string($json) ? json_decode($json, true) : $json;
    $out = [];
    foreach ((array)$v as $d) {
        $u = is_array($d) ? ($d['link'] ?? $d['url'] ?? '') : $d;
        if (is_string($u) && preg_match('~^https?://~i', $u)) $out[] = $u;
    }
    return $out;
}

/**
 * Every money movement in [from, to], one shape for all sources:
 *   src, kind (in|out), date (Y-m-d), amount, counted (bool), ref, party, category, details, status, link, docs [[label, url], ...]
 * Also returns 'foreign' (approved donations in other currencies) and 'failed' (sources that could not be read).
 */
/** SQL for the year*100+month a fee payment is FOR (fee_payments.academic_year holds the calendar year, month the month name). */
const FO_FEE_FOR_YM = "(CASE WHEN TRIM(fp.academic_year::text) ~ '^[0-9]{4}$' THEN TRIM(fp.academic_year::text)::int END * 100 +
    CASE fp.month WHEN 'January' THEN 1 WHEN 'February' THEN 2 WHEN 'March' THEN 3 WHEN 'April' THEN 4 WHEN 'May' THEN 5 WHEN 'June' THEN 6
                  WHEN 'July' THEN 7 WHEN 'August' THEN 8 WHEN 'September' THEN 9 WHEN 'October' THEN 10 WHEN 'November' THEN 11 WHEN 'December' THEN 12 END)";

/** YYYYMM of a date, as an int. */
function fo_ymi(string $date): int { return (int)substr($date, 0, 4) * 100 + (int)substr($date, 5, 2); }

/**
 * $feeFor: count fees by the month they are FOR (every month the period touches) instead of the day they were collected.
 * Only Fees change; e-Mart and everything else stay on their own dates.
 */
function fo_rows($con, string $from, string $to, ?array $settings = null, bool $feeFor = false): array
{
    $settings = $settings ?? fo_settings($con);
    $B = fo_base();
    $rows = []; $foreign = []; $failed = [];
    $d = fn($v) => $v ? substr((string)$v, 0, 10) : null;

    // Donations
    $r = fo_q($con, "SELECT pd.donationid, pd.amount, UPPER(COALESCE(NULLIF(TRIM(pd.currency), ''), 'INR')) AS cur, pd.transactionid,
                            COALESCE(NULLIF(pd.bank_receipt_date::text, '')::date, pd.timestamp::date) AS dt, pd.status, ud.fullname
        FROM donation_paymentdata pd
        LEFT JOIN LATERAL (SELECT fullname FROM donation_userdata u WHERE u.tel = pd.tel LIMIT 1) ud ON true
        WHERE LOWER(TRIM(pd.status)) = 'approved'
          AND COALESCE(NULLIF(pd.bank_receipt_date::text, '')::date, pd.timestamp::date) BETWEEN $1 AND $2
        ORDER BY 6, 1", [$from, $to]);
    if ($r === null) $failed[] = 'donation';
    foreach ($r ?? [] as $x) {
        $row = ['src' => 'donation', 'kind' => 'in', 'date' => $d($x['dt']), 'amount' => (float)$x['amount'], 'counted' => true,
                'ref' => $x['donationid'], 'party' => $x['fullname'], 'category' => 'Donation', 'details' => $x['transactionid'] ? 'Transaction ' . $x['transactionid'] : '',
                'status' => $x['status'], 'link' => $B . '/rssi-member/donationinfo_admin.php?searchField=' . rawurlencode($x['donationid']),
                'docs' => [['Donation invoice', $B . '/donation_invoice.php?searchField=' . rawurlencode($x['donationid'])]]];
        if ($x['cur'] !== 'INR') { $row['counted'] = false; $row['details'] = trim($x['cur'] . ' ' . number_format((float)$x['amount'], 2) . ' – not added (other currency). ' . $row['details']); $foreign[] = $row + ['currency' => $x['cur']]; }
        $rows[] = $row;
    }

    // Fees
    // fee payments made by e-Mart orders (their items that are not cash-flow items) go under e-Mart, not Fees – needs emart_orders.payment_id
    $hasPid = ($t = fo_q($con, "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'emart_orders' AND column_name = 'payment_id') AS ok")) && $t[0]['ok'] === 't';
    $r = fo_q($con, "SELECT fp.id, fp.student_id, s.studentname, fp.amount, fp.payment_type, fp.transaction_id, fp.collection_date::date AS dt,
                            fp.month, fp.academic_year, fc.category_name, m.fullname AS collector
        FROM fee_payments fp
        LEFT JOIN rssimyprofile_student s ON s.student_id = fp.student_id
        LEFT JOIN fee_categories fc ON fc.id = fp.category_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = fp.collected_by
        WHERE " . ($feeFor ? FO_FEE_FOR_YM . " BETWEEN $1::int AND $2::int" : "fp.collection_date::date BETWEEN $1 AND $2") . ($hasPid ? "
          AND NOT EXISTS (SELECT 1 FROM emart_orders o WHERE o.payment_id::text = fp.id::text)" : "") . "
        ORDER BY fp.collection_date, fp.id", $feeFor ? [fo_ymi($from), fo_ymi($to)] : [$from, $to]);
    if ($r === null) $failed[] = 'fees';
    $monNo = array_flip(['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']);
    foreach ($r ?? [] as $x) {
        // by the month it is for: dated the 1st of that month, so it lands in that month's chart bar
        $forDate = $feeFor && isset($monNo[$x['month']]) ? sprintf('%04d-%02d-01', (int)$x['academic_year'], $monNo[$x['month']] + 1) : null;
        $rows[] = ['src' => 'fees', 'kind' => 'in', 'date' => $forDate ?? $d($x['dt']), 'amount' => (float)$x['amount'], 'counted' => true,
                   'ref' => $x['transaction_id'] ?: ('Payment ' . $x['id']), 'party' => trim(($x['studentname'] ?? '') . ' (' . $x['student_id'] . ')'),
                   'category' => $x['category_name'] ?: 'Fee', 'details' => trim('For ' . $x['month'] . ' ' . $x['academic_year'] . ' · ' . ucfirst((string)$x['payment_type']) . ($feeFor && $x['dt'] ? ' · collected ' . date('j M Y', strtotime($x['dt'])) : '') . ($x['collector'] ? ' · collected by ' . $x['collector'] : '')),
                   'status' => 'Collected', 'link' => $B . '/rssi-member/fee_payments_report.php', 'docs' => []];
    }

    // Cash flow (both ways)
    $ex = array_map('mb_strtolower', $settings['excluded']);
    $r = fo_q($con, "SELECT ct.id, ct.transaction_date AS dt, ct.type, ct.amount, ct.notes, ct.receipt_drive_url, cc.name AS cat, m.fullname AS who
        FROM cashflow_transactions ct
        LEFT JOIN cashflow_categories cc ON cc.id = ct.category_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = ct.created_by
        WHERE ct.transaction_date BETWEEN $1 AND $2
        ORDER BY ct.transaction_date, ct.id", [$from, $to]);
    if ($r === null) $failed[] = 'cashflow';
    foreach ($r ?? [] as $x) {
        $in = $x['type'] === 'earning';
        $counted = !in_array(mb_strtolower((string)$x['cat']), $ex, true);
        $rows[] = ['src' => $in ? 'cashflow_in' : 'cashflow_out', 'kind' => $in ? 'in' : 'out', 'date' => $d($x['dt']), 'amount' => (float)$x['amount'], 'counted' => $counted,
                   'ref' => 'CF-' . $x['id'], 'party' => $x['who'], 'category' => $x['cat'] ?: 'Uncategorised',
                   'details' => trim((string)$x['notes']) . ($counted ? '' : ' (category left out of totals)'), 'status' => '',
                   'link' => $B . '/rssi-member/cashflow.php', 'docs' => $x['receipt_drive_url'] ? [['Receipt', $x['receipt_drive_url']]] : []];
    }

    // e-Mart: the part of paid orders that went to fee_payments (items that are not cash-flow items).
    // Cash-flow items of the same orders are already in Cash flow in ("eMart Purchase …"), so they are not repeated here.
    if ($hasPid) {
        $r = fo_q($con, "SELECT fp.id, fp.amount, fp.collection_date::date AS dt, fp.payment_type, fp.transaction_id, fp.student_id,
                                o.order_id, o.order_number, COALESCE(s.studentname, m2.fullname) AS who, m.fullname AS collector
            FROM fee_payments fp
            JOIN LATERAL (SELECT order_id, order_number FROM emart_orders o WHERE o.payment_id::text = fp.id::text ORDER BY order_id LIMIT 1) o ON true
            LEFT JOIN rssimyprofile_student s ON s.student_id = fp.student_id
            LEFT JOIN rssimyaccount_members m2 ON m2.associatenumber = fp.student_id
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = fp.collected_by
            WHERE fp.collection_date::date BETWEEN $1 AND $2
            ORDER BY fp.collection_date, fp.id", [$from, $to]);
        if ($r === null) $failed[] = 'emart';
        foreach ($r ?? [] as $x) {
            $rows[] = ['src' => 'emart', 'kind' => 'in', 'date' => $d($x['dt']), 'amount' => (float)$x['amount'], 'counted' => true,
                       'ref' => $x['order_number'] ?: ('Order ' . $x['order_id']), 'party' => trim(($x['who'] ?? '') . ' (' . $x['student_id'] . ')'), 'category' => 'e-Mart order',
                       'details' => trim(ucfirst((string)$x['payment_type']) . ($x['transaction_id'] ? ' · ' . $x['transaction_id'] : '') . ($x['collector'] ? ' · billed by ' . $x['collector'] : '') . ' · items not in Cash flow'),
                       'status' => 'Paid', 'link' => $B . '/rssi-member/emart_orders.php?search=' . rawurlencode((string)$x['order_number']), 'docs' => []];
        }
    }

    // Salary: net pay of payslips whose month ends inside the period
    // month and year are checked before they are turned into a date (CASE), so an odd old row cannot stop the query
    $r = fo_q($con, "WITH e AS (
            SELECT payslip_entry_id::text AS id, employeeid::text AS emp, TRIM(paymonth::text) AS mo, TRIM(payyear::text) AS yr,
                   CASE WHEN TRIM(paymonth::text) ~ '^(0?[1-9]|1[0-2])$' AND TRIM(payyear::text) ~ '^[0-9]{4}$'
                        THEN (make_date(TRIM(payyear::text)::int, TRIM(paymonth::text)::int, 1) + INTERVAL '1 month - 1 day')::date END AS dt
            FROM payslip_entry)
        SELECT e.id AS payslip_entry_id, e.emp AS employeeid, m.fullname, e.mo::int AS mo, e.yr::int AS yr, e.dt,
               COALESCE(SUM(c.amount) FILTER (WHERE c.components::text = 'Earning'), 0) AS earn,
               COALESCE(SUM(c.amount) FILTER (WHERE c.components::text = 'Deduction'), 0) AS ded
        FROM e
        LEFT JOIN payslip_component c ON c.payslip_entry_id::text = e.id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber::text = e.emp
        WHERE e.dt BETWEEN $1 AND $2
        GROUP BY 1, 2, 3, 4, 5, 6 ORDER BY 6, 3", [$from, $to]);
    if ($r === null) $failed[] = 'salary';
    foreach ($r ?? [] as $x) {
        $rows[] = ['src' => 'salary', 'kind' => 'out', 'date' => $d($x['dt']), 'amount' => round((float)$x['earn'] - (float)$x['ded'], 2), 'counted' => true,
                   'ref' => $x['payslip_entry_id'], 'party' => trim(($x['fullname'] ?? '') . ' (' . $x['employeeid'] . ')'), 'category' => 'Net pay',
                   'details' => date('F Y', mktime(0, 0, 0, (int)$x['mo'], 1, (int)$x['yr'])) . ' · earnings ' . number_format((float)$x['earn'], 2) . ' − deductions ' . number_format((float)$x['ded'], 2),
                   'status' => 'Payslip issued', 'link' => $B . '/rssi-member/payslip.php?ref=' . rawurlencode($x['payslip_entry_id']),
                   'docs' => [['Payslip', $B . '/rssi-member/payslip.php?ref=' . rawurlencode($x['payslip_entry_id'])]]];
    }

    // Third-party payments (rent and other vendors)
    $r = fo_q($con, "SELECT tp.id, tp.request_number, tp.amount, tp.payment_date AS dt, tp.category, tp.purpose, tp.invoice_number, tp.status, tp.payment_mode,
                            tp.transaction_id, tp.bill_document_path, tp.payment_proof_path, v.vendor_name
        FROM third_party_payments tp LEFT JOIN third_party_vendors v ON v.vendor_id = tp.vendor_id
        WHERE tp.status IN ('Paid', 'Closed') AND COALESCE(tp.payment_status, 'Success') <> 'Failed'
          AND tp.payment_date BETWEEN $1 AND $2
        ORDER BY tp.payment_date, tp.id", [$from, $to]);
    if ($r === null) $failed[] = 'thirdparty';
    foreach ($r ?? [] as $x) {
        $docs = [];
        if ($x['bill_document_path']) $docs[] = ['Bill', $x['bill_document_path']];
        if ($x['payment_proof_path']) $docs[] = ['Payment proof', $x['payment_proof_path']];
        $rows[] = ['src' => 'thirdparty', 'kind' => 'out', 'date' => $d($x['dt']), 'amount' => (float)$x['amount'], 'counted' => true,
                   'ref' => $x['request_number'], 'party' => $x['vendor_name'], 'category' => $x['category'] ?: 'Other',
                   'details' => trim((string)$x['purpose'] . ($x['invoice_number'] ? ' · invoice ' . $x['invoice_number'] : '') . ($x['transaction_id'] ? ' · UTR ' . $x['transaction_id'] : '')),
                   'status' => $x['status'], 'link' => $B . '/rssi-member/third_party_submission.php?tab=process&academic_year=all&open=' . rawurlencode((string)$x['request_number']), 'docs' => $docs];
    }

    // Reimbursements paid
    $hasItems = ($t = fo_q($con, "SELECT to_regclass('public.claim_items') IS NOT NULL AS ok")) && $t[0]['ok'] === 't';
    $r = fo_q($con, "SELECT c.reimbid, c.registrationid, COALESCE(m.fullname, s.studentname) AS who, COALESCE(c.approvedamount, 0) AS amt,
                            NULLIF(c.transfereddate::text, '')::date AS dt, c.selectclaimheadfromthelistbelow AS head, c.claimstatus, c.transactionid,
                            c.uploadeddocuments" . ($hasItems ? ", (SELECT json_agg(ci.documents ORDER BY ci.line_no) FROM claim_items ci WHERE ci.reimbid = c.reimbid) AS item_docs" : ", NULL AS item_docs") . "
        FROM claim c
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = c.registrationid
        LEFT JOIN rssimyprofile_student s ON s.student_id = c.registrationid
        WHERE c.claimstatus = 'Claim settled' AND NULLIF(c.transfereddate::text, '')::date BETWEEN $1 AND $2
        ORDER BY 5, 1", [$from, $to]);
    if ($r === null) $failed[] = 'reimbursement';
    foreach ($r ?? [] as $x) {
        $links = [];
        foreach ((array)json_decode((string)$x['item_docs'], true) as $set) foreach (fo_doc_links($set) as $u) $links[] = $u;
        if (!$links && preg_match('~^https?://~i', (string)$x['uploadeddocuments'])) $links[] = $x['uploadeddocuments'];
        $docs = [];
        foreach (array_values(array_unique($links)) as $i => $u) $docs[] = [count($links) > 1 ? 'Bill ' . ($i + 1) : 'Bill', $u];
        $rows[] = ['src' => 'reimbursement', 'kind' => 'out', 'date' => $d($x['dt']), 'amount' => (float)$x['amt'], 'counted' => true,
                   'ref' => $x['reimbid'], 'party' => trim(($x['who'] ?? '') . ' (' . $x['registrationid'] . ')'), 'category' => $x['head'] ?: 'Claim',
                   'details' => $x['transactionid'] ? 'Transaction ' . $x['transactionid'] : '', 'status' => $x['claimstatus'],
                   'link' => $B . '/rssi-member/reimbursementstatus.php?reimbid=' . rawurlencode($x['reimbid']), 'docs' => $docs];
    }

    usort($rows, fn($a, $b) => [$a['date'], $a['src']] <=> [$b['date'], $b['src']]);
    return ['rows' => $rows, 'foreign' => $foreign, 'failed' => $failed];
}

/** Totals by source and by month (counted rows only), and how many rows were left out. */
function fo_summarise(array $rows): array
{
    $s = ['in' => 0.0, 'out' => 0.0, 'by' => [], 'months' => [], 'left_out' => 0, 'left_out_amt' => 0.0];
    foreach (FO_SOURCES as $k => $_) $s['by'][$k] = ['amount' => 0.0, 'n' => 0, 'all_n' => 0, 'all_amt' => 0.0];
    foreach ($rows as $r) {
        $s['by'][$r['src']]['all_n']++;
        $s['by'][$r['src']]['all_amt'] += $r['amount'];
        if (!$r['counted']) { $s['left_out']++; $s['left_out_amt'] += $r['amount']; continue; }
        $s[$r['kind']] += $r['amount'];
        $s['by'][$r['src']]['amount'] += $r['amount'];
        $s['by'][$r['src']]['n']++;
        $ym = substr($r['date'], 0, 7);
        $s['months'][$ym] = $s['months'][$ym] ?? ['in' => 0.0, 'out' => 0.0];
        $s['months'][$ym][$r['kind']] += $r['amount'];
    }
    ksort($s['months']);
    $s['net'] = $s['in'] - $s['out'];
    return $s;
}

/** Each month from $from to $to as YYYY-MM (for the chart, so empty months show too). */
function fo_month_list(string $from, string $to): array
{
    $out = []; $c = substr($from, 0, 7) . '-01';
    while (substr($c, 0, 7) <= substr($to, 0, 7) && count($out) < 120) { $out[] = substr($c, 0, 7); $c = date('Y-m-d', strtotime($c . ' +1 month')); }
    return $out;
}

/** Latest balance of each bank account (removed entries ignored), plus the history. */
function fo_bank($con): array
{
    $b = ['accounts' => [], 'total' => null, 'as_of' => null, 'history' => []];
    if (!fo_ready($con)) return $b;
    $b['accounts'] = fo_q($con, "SELECT DISTINCT ON (account_name) id, account_name, as_of, amount FROM finance_bank_balances
        WHERE deleted_at IS NULL ORDER BY account_name, as_of DESC, id DESC") ?? [];
    if ($b['accounts']) {
        $b['total'] = array_sum(array_map(fn($a) => (float)$a['amount'], $b['accounts']));
        $b['as_of'] = max(array_column($b['accounts'], 'as_of'));
    }
    $b['history'] = fo_q($con, "SELECT b.id, b.as_of, b.account_name, b.amount, b.note, b.entered_at, COALESCE(m.fullname, b.entered_by) AS who
        FROM finance_bank_balances b LEFT JOIN rssimyaccount_members m ON m.associatenumber = b.entered_by
        WHERE b.deleted_at IS NULL ORDER BY b.as_of DESC, b.id DESC LIMIT 24") ?? [];
    return $b;
}

/**
 * Run rate over the last $n complete months (the month running now is left out, since it is not over):
 * average money in and out a month, and how many months the bank balance lasts at that pace.
 */
function fo_run_rate($con, int $n, ?float $balance, ?array $settings = null): array
{
    $n = in_array($n, [3, 6, 12], true) ? $n : 3;
    $to = date('Y-m-t', strtotime('first day of last month'));
    $from = date('Y-m-01', strtotime("first day of -$n month"));
    $s = fo_summarise(fo_rows($con, $from, $to, $settings)['rows']);
    $avgIn = $s['in'] / $n; $avgOut = $s['out'] / $n; $burn = $avgOut - $avgIn;
    $months = ($balance !== null && $burn > 0) ? $balance / $burn : null;
    return ['n' => $n, 'from' => $from, 'to' => $to, 'avg_in' => $avgIn, 'avg_out' => $avgOut, 'burn' => $burn,
            'months' => $months, 'until' => $months !== null ? date('M Y', strtotime('+' . (int)floor($months) . ' month')) : null,
            'avg_out_only' => ($balance !== null && $avgOut > 0) ? $balance / $avgOut : null];
}

/** What is owed today, both ways. Fee dues use the Fee collection calculation for the current month. */
function fo_dues($con): array
{
    $d = ['to_us' => [], 'by_us' => [], 'failed' => []];
    // fees still owed (students active now, and students who left with dues)
    try {
        require_once __DIR__ . '/fee_ledger.php';
        $y = date('Y'); $m = date('m');
        foreach (['Active' => 'Fees owed by current students', 'Inactive' => 'Fees owed by students who left'] as $st => $label) {
            $students = fl_fetch_students($con, ['status' => $st, 'year' => $y, 'month' => $m]);
            $sum = 0.0; $n = 0;
            foreach (fl_compute($con, $students, $y, $m) as $row) if ((float)$row['due_amount'] > 0.009) { $sum += (float)$row['due_amount']; $n++; }
            $d['to_us'][] = ['label' => $label, 'amount' => $sum, 'n' => $n, 'unit' => 'students', 'link' => 'fee_collection.php?status=' . $st . '&month_year=' . $y . '-' . $m];
        }
    } catch (Throwable $e) {
        error_log('[finance] fee dues: ' . $e->getMessage());
        $d['failed'][] = 'Fee dues';
    }
    $one = function (string $label, string $sql, string $unit, string $link, string $side) use ($con, &$d) {
        $r = fo_q($con, $sql);
        if ($r === null) { $d['failed'][] = $label; return; }
        $d[$side][] = ['label' => $label, 'amount' => (float)($r[0]['amt'] ?? 0), 'n' => (int)($r[0]['n'] ?? 0), 'unit' => $unit, 'link' => $link];
    };
    $one('Donations waiting for review', "SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amt FROM donation_paymentdata
          WHERE (status IS NULL OR TRIM(status) = '' OR LOWER(TRIM(status)) IN ('pending', 'under review'))
            AND UPPER(COALESCE(NULLIF(TRIM(currency), ''), 'INR')) = 'INR'", 'donations', 'donationinfo_admin.php', 'to_us');
    $one('Reimbursements approved, not paid', "SELECT COUNT(*) AS n, COALESCE(SUM(COALESCE(approvedamount, totalbillamount)), 0) AS amt FROM claim WHERE claimstatus = 'Approved'",
         'claims', 'reimbursementstatus.php?source=work', 'by_us');
    $one('Claims still under review', "SELECT COUNT(*) AS n, COALESCE(SUM(totalbillamount), 0) AS amt FROM claim
          WHERE claimstatus IS NULL OR claimstatus IN ('Under review', 'Review', 'In progress', 'On hold')", 'claims', 'reimbursementstatus.php?source=work', 'by_us');
    $one('Third-party requests waiting for payment', "SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amt FROM third_party_payments
          WHERE COALESCE(status, 'Pending') IN ('Pending', 'Approved')", 'requests', 'third_party_submission.php?tab=process&status=open&academic_year=all', 'by_us');
    $d['to_us_total'] = array_sum(array_column($d['to_us'], 'amount'));
    $d['by_us_total'] = array_sum(array_column($d['by_us'], 'amount'));
    return $d;
}

/* ---------------------------------------------------------------- CSV */

function fo_csv_open(string $filename)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.\-]/', '_', $filename) . '"');
    header('Cache-Control: no-store');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");   // so Excel reads ₹ and Hindi names correctly
    return $o;
}

/** Spreadsheet programs run cells that start with = + - @ as formulas; keep text as text. */
function fo_cell($v)
{
    if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) return "'" . $v;
    return $v;
}

function fo_csv_transactions($out, array $rows): void
{
    fputcsv($out, ['Date', 'Source', 'In/Out', 'Amount (INR)', 'Counted in totals', 'Category', 'Name', 'Reference', 'Details', 'Status', 'Open in portal', 'Documents']);
    foreach ($rows as $r) {
        fputcsv($out, array_map('fo_cell', [date('d-m-Y', strtotime($r['date'])), FO_SOURCES[$r['src']]['label'], $r['kind'] === 'in' ? 'In' : 'Out',
            number_format($r['amount'], 2, '.', ''), $r['counted'] ? 'Yes' : 'No', $r['category'], $r['party'], $r['ref'], $r['details'], $r['status'], $r['link'],
            implode(' | ', array_map(fn($x) => $x[1], $r['docs']))]));
    }
}

function fo_csv_documents($out, array $rows): int
{
    fputcsv($out, ['Date', 'Source', 'Reference', 'Name', 'Amount (INR)', 'Document', 'Link']);
    $n = 0;
    foreach ($rows as $r) foreach ($r['docs'] as [$label, $url]) {
        fputcsv($out, array_map('fo_cell', [date('d-m-Y', strtotime($r['date'])), FO_SOURCES[$r['src']]['label'], $r['ref'], $r['party'], number_format($r['amount'], 2, '.', ''), $label, $url]));
        $n++;
    }
    return $n;
}

/** Admin, or a role given finance_overview.php in the Access Panel. */
function fo_allowed($con, ?string $role): bool
{
    if ($role === 'Admin') return true;
    $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['finance_overview.php']);
    return $r && pg_num_rows($r) > 0 && class_exists('MenuConfig') && MenuConfig::canAccessPage('finance_overview.php');
}

/** One row in the short form the page's entry list uses. */
function fo_compact(array $r): array
{
    return [$r['src'], $r['date'], round($r['amount'], 2), $r['counted'] ? 1 : 0, $r['category'], $r['party'], $r['ref'], $r['details'], $r['status'], $r['link'], $r['docs']];
}

/** Totals by source and category: [src][category] => [n, amount (counted), off_n, off_amount (not counted)]. */
function fo_by_category(array $rows): array
{
    $c = [];
    foreach ($rows as $r) {
        $k = (string)($r['category'] ?? '') !== '' ? $r['category'] : 'Other';
        $x = &$c[$r['src']][$k];
        $x = $x ?? [0, 0.0, 0, 0.0];
        if ($r['counted']) { $x[0]++; $x[1] += $r['amount']; } else { $x[2]++; $x[3] += $r['amount']; }
        unset($x);
    }
    foreach ($c as &$cats) uasort($cats, fn($a, $b) => ($b[1] + $b[3]) <=> ($a[1] + $a[3]));
    return $c;
}

function fo_has_col($con, string $table, string $col): bool
{
    $r = fo_q($con, "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = $1 AND column_name = $2) AS ok", [$table, $col]);
    return $r && $r[0]['ok'] === 't';
}

/**
 * Quantity sold per item in e-Mart orders, as [[item, unit, quantity], ...] sorted by name.
 * $cashflow false: items that are not cash-flow items, of orders whose fee payment is in the period (what the e-Mart line holds).
 * $cashflow true:  cash-flow items of paid (cash / online) orders placed in the period (what Cash flow in holds as "eMart Purchase").
 */
function fo_emart_qty($con, string $from, string $to, bool $cashflow): ?array
{
    $cf = fo_has_col($con, 'emart_order_items', 'is_cashflow') ? "COALESCE(oi.is_cashflow, si.is_cashflow, false)" : "COALESCE(si.is_cashflow, false)";
    $unit = fo_has_col($con, 'emart_order_items', 'unit_name') ? "COALESCE(NULLIF(oi.unit_name, ''), 'Unit')" : "'Unit'";
    if ($cashflow) {
        $ord = "SELECT o.order_id FROM emart_orders o WHERE o.order_date::date BETWEEN $1 AND $2 AND LOWER(COALESCE(o.payment_mode, '')) IN ('cash', 'online')";
    } else {
        if (!fo_has_col($con, 'emart_orders', 'payment_id')) return [];
        $ord = "SELECT DISTINCT o.order_id FROM fee_payments fp JOIN emart_orders o ON o.payment_id::text = fp.id::text WHERE fp.collection_date::date BETWEEN $1 AND $2";
    }
    $r = fo_q($con, "WITH ord AS ($ord)
        SELECT COALESCE(si.item_name, 'Item ' || oi.product_id) AS name, $unit AS unit, SUM(oi.quantity) AS qty
        FROM emart_order_items oi JOIN ord ON ord.order_id = oi.order_id LEFT JOIN stock_item si ON si.item_id = oi.product_id
        WHERE " . ($cashflow ? '' : 'NOT ') . "$cf
        GROUP BY 1, 2 ORDER BY 1, 2", [$from, $to]);
    if ($r === null) return null;
    return array_map(fn($x) => [$x['name'], $x['unit'], (float)$x['qty']], $r);
}

/**
 * Summary behind Cash flow in (counted entries): e-Mart items with the quantity sold, and the other categories (no quantity).
 * Item names come from the "eMart Purchase - <item> | Buyer: …" notes; quantities from the matching e-Mart order lines.
 */
function fo_cashflow_in_summary($con, array $rows, string $from, string $to): array
{
    $names = []; $cats = [];
    foreach ($rows as $r) {
        if ($r['src'] !== 'cashflow_in' || !$r['counted']) continue;
        if (preg_match('/^\s*eMart Purchase\s*-\s*(.+?)\s*(\||$)/iu', (string)$r['details'], $m)) $names[mb_strtolower($m[1])] = $m[1];
        else $cats[$r['category'] ?: 'Uncategorised'] = true;
    }
    $qty = [];
    foreach (fo_emart_qty($con, $from, $to, true) ?? [] as [$n, $u, $q]) $qty[mb_strtolower($n)][] = [$n, $u, $q];
    $items = [];
    foreach ($names as $low => $n) {
        if (isset($qty[$low])) foreach ($qty[$low] as $x) $items[] = $x;
        else $items[] = [$n, '', null];   // no matching order line found: name only
    }
    usort($items, fn($a, $b) => strcasecmp($a[0], $b[0]));
    $cats = array_keys($cats);
    sort($cats, SORT_NATURAL | SORT_FLAG_CASE);
    return ['items' => $items, 'categories' => $cats];
}

/**
 * Fees that cross the period: collected in it but for a month outside it (default), or – with $feeFor – for a month in it
 * but collected outside it. Returns ['by_month' => [[label, n, amount]], 'rows' => [[student_id, name, for, category, amount, collected, collector]], 'total', 'n'].
 */
function fo_fee_crossing($con, string $from, string $to, bool $feeFor): ?array
{
    $hasPid = fo_has_col($con, 'emart_orders', 'payment_id');
    $ym = FO_FEE_FOR_YM;
    $cond = $feeFor
        ? "$ym BETWEEN $1::int AND $2::int AND NOT (fp.collection_date::date BETWEEN $3 AND $4)"
        : "fp.collection_date::date BETWEEN $3 AND $4 AND ($ym IS NULL OR $ym NOT BETWEEN $1::int AND $2::int)";
    $r = fo_q($con, "SELECT fp.student_id, s.studentname, fp.month, fp.academic_year, $ym AS ym, fc.category_name, fp.amount, fp.collection_date::date AS dt,
                            COALESCE(m.fullname, fp.collected_by) AS collector
        FROM fee_payments fp
        LEFT JOIN rssimyprofile_student s ON s.student_id = fp.student_id
        LEFT JOIN fee_categories fc ON fc.id = fp.category_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = fp.collected_by
        WHERE $cond" . ($hasPid ? " AND NOT EXISTS (SELECT 1 FROM emart_orders o WHERE o.payment_id::text = fp.id::text)" : "") . "
        ORDER BY ym NULLS FIRST, fp.collection_date, fp.student_id", [fo_ymi($from), fo_ymi($to), $from, $to]);
    if ($r === null) return null;
    $by = []; $rows = []; $tot = 0.0;
    foreach ($r as $x) {
        $label = $x['ym'] !== null ? trim($x['month'] . ' ' . $x['academic_year']) : 'Month not given';
        $by[$label] = [$label, ($by[$label][1] ?? 0) + 1, ($by[$label][2] ?? 0) + (float)$x['amount']];
        $rows[] = [$x['student_id'], $x['studentname'], $label, $x['category_name'] ?: 'Fee', (float)$x['amount'], $x['dt'], $x['collector']];
        $tot += (float)$x['amount'];
    }
    return ['by_month' => array_values($by), 'rows' => $rows, 'total' => $tot, 'n' => count($rows)];
}
