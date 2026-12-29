<?php
require_once __DIR__ . "/../../bootstrap.php";

/*
 * Finance overview helpers (util/finance_overview.php):
 *   GET  action=dues                          what is owed today (JSON)
 *   GET  action=export&what=all|docs|<source> CSV for the period (same period inputs as the page)
 *   POST action=bank_add | bank_delete        bank balances for the run rate
 *   POST action=settings                      cash flow categories left out of totals (e-Mart is never added; include_emart stays false)
 */
$action = (string)($_REQUEST['action'] ?? '');
$isExport = $action === 'export';
if (!$isExport) header('Content-Type: application/json');
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    if ($isExport) exit('Your session has ended. Please log in again.');
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . "/../../util/finance_overview.php";
date_default_timezone_set('Asia/Kolkata');

$fail = function (int $code, string $msg) use ($isExport) {
    http_response_code($code);
    if ($isExport) exit($msg);
    echo json_encode(['ok' => false, 'message' => $msg]);
    exit;
};
if (!fo_allowed($con, $role ?? null)) $fail(403, 'You do not have access to the finance overview.');
$me = (string)$associatenumber;
$feeFor = !empty($_GET['fee_for']);   // page tick-box: fees by the month they are for

if ($isExport) {
    $p = fo_period($con, $_GET);
    $what = (string)($_GET['what'] ?? 'all');
    if ($what !== 'all' && $what !== 'docs' && !isset(FO_SOURCES[$what])) $fail(400, 'Unknown download.');
    $data = fo_rows($con, $p['from'], $p['to'], null, $feeFor);
    $rows = $what === 'all' || $what === 'docs' ? $data['rows'] : array_values(array_filter($data['rows'], fn($r) => $r['src'] === $what));
    $tag = $p['from'] . '_to_' . $p['to'];
    $name = ['all' => 'finance_all_transactions', 'docs' => 'finance_documents'][$what] ?? ('finance_' . $what);
    $o = fo_csv_open($name . '_' . $tag . '.csv');
    if ($what === 'docs') fo_csv_documents($o, $rows);
    else fo_csv_transactions($o, $rows);
    if ($data['failed']) fputcsv($o, ['Note: could not read ' . implode(', ', $data['failed']) . ' – these rows are missing.']);
    fclose($o);
    exit;
}

if ($action === 'rows') {
    // entries for one source (and category), asked for from the page's "Show entries"
    $p = fo_period($con, $_GET);
    $src = (string)($_GET['src'] ?? '');
    $cat = (string)($_GET['cat'] ?? '');
    if ($src !== '' && !isset(FO_SOURCES[$src])) $fail(400, 'Unknown source.');
    $data = fo_rows($con, $p['from'], $p['to'], null, $feeFor);
    $out = [];
    foreach ($data['rows'] as $r) {
        if ($src !== '' && $r['src'] !== $src) continue;
        if ($cat !== '' && ((string)$r['category'] !== '' ? $r['category'] : 'Other') !== $cat) continue;
        $out[] = fo_compact($r);
    }
    echo json_encode(['ok' => true, 'rows' => $out, 'failed' => $data['failed']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'items') {
    // what the e-Mart / Cash flow in totals are made of, for the pop-up on the page
    $p = fo_period($con, $_GET);
    $src = (string)($_GET['src'] ?? '');
    if ($src === 'fees') {
        $x = fo_fee_crossing($con, $p['from'], $p['to'], $feeFor);
        if ($x === null) $fail(500, 'Could not read the fees.');
        echo json_encode(['ok' => true, 'label' => $p['label'], 'fee_for' => $feeFor] + $x, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($src === 'emart') {
        $items = fo_emart_qty($con, $p['from'], $p['to'], false);
        if ($items === null) $fail(500, 'Could not read the e-Mart items.');
        echo json_encode(['ok' => true, 'label' => $p['label'], 'items' => $items, 'categories' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($src === 'cashflow_in') {
        echo json_encode(['ok' => true, 'label' => $p['label']] + fo_cashflow_in_summary($con, fo_rows($con, $p['from'], $p['to'])['rows'], $p['from'], $p['to']), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $fail(400, 'Unknown source.');
}

if ($action === 'dues') {
    echo json_encode(['ok' => true] + fo_dues($con));
    exit;
}

// changes: POST from the page only (the page sends this header; other sites cannot)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_FINANCE'] ?? '') !== '1') $fail(400, 'Bad request.');
if (!fo_ready($con)) $fail(409, 'Please run migrations/finance_overview.sql first.');

if ($action === 'bank_add') {
    $asOf = (string)($_POST['as_of'] ?? '');
    $acc = trim(mb_substr((string)($_POST['account_name'] ?? ''), 0, 80)) ?: 'Main account';
    $amt = str_replace([',', '₹', ' '], '', (string)($_POST['amount'] ?? ''));
    $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 300));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) || !strtotime($asOf)) $fail(400, 'Please give the date of the balance.');
    if ($asOf > date('Y-m-d')) $fail(400, 'The date cannot be in the future.');
    if (!is_numeric($amt) || abs((float)$amt) > 1e12) $fail(400, 'Please give the balance as a number.');
    $r = pg_query_params($con, "INSERT INTO finance_bank_balances (as_of, account_name, amount, note, entered_by) VALUES ($1, $2, $3, $4, $5) RETURNING id",
        [$asOf, $acc, round((float)$amt, 2), $note ?: null, $me]);
    if (!$r) $fail(500, 'Could not save the balance.');
    echo json_encode(['ok' => true, 'id' => (int)pg_fetch_result($r, 0, 0)]);
    exit;
}

if ($action === 'bank_delete') {
    $id = (int)($_POST['id'] ?? 0);
    $r = pg_query_params($con, "UPDATE finance_bank_balances SET deleted_at = now(), deleted_by = $1 WHERE id = $2 AND deleted_at IS NULL", [$me, $id]);
    if (!$r || pg_affected_rows($r) !== 1) $fail(404, 'That entry was not found.');
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'settings') {
    $known = array_column(fo_cashflow_categories($con), 'name');
    $ex = array_values(array_intersect($known, (array)($_POST['excluded'] ?? [])));
    $em = !empty($_POST['include_emart']);
    $arr = '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $ex)) . '}';
    $r = pg_query_params($con, "INSERT INTO finance_settings (id, excluded_cashflow_categories, include_emart, updated_by, updated_at) VALUES (1, $1::text[], $2, $3, now())
        ON CONFLICT (id) DO UPDATE SET excluded_cashflow_categories = EXCLUDED.excluded_cashflow_categories, include_emart = EXCLUDED.include_emart,
                                      updated_by = EXCLUDED.updated_by, updated_at = now()", [$arr, $em ? 't' : 'f', $me]);
    if (!$r) $fail(500, 'Could not save the settings.');
    echo json_encode(['ok' => true]);
    exit;
}

$fail(400, 'Unknown action.');
