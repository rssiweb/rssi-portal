<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only: refuse requests from anyone who is not logged in.
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . "/../../util/fee_away_util.php";
date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json');

/*
 * Away months – mark or remove from the student's fee card (get_payment_history.php).
 * POST action=check  student_id, from, to, move_admission (0/1), admission_to  → what would change (nothing saved)
 * POST action=mark   same fields + reason (+ confirm=1 when check gave warnings)
 * POST action=remove student_id, id
 * Who: Admin, or anyone with access to Fee collection. Past months and the current month only.
 */
$out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'message' => 'Method not allowed'], 405);
if (!fa_can_mark()) $out(['ok' => false, 'message' => 'You do not have access to mark months away.'], 403);
if (!fl_has_away($con)) $out(['ok' => false, 'message' => 'Please run migrations/student_away_months.sql first.']);
if (!fl_has_away_keep($con)) $out(['ok' => false, 'message' => 'Please run migrations/student_away_months_keep.sql first.']);

$action = $_POST['action'] ?? '';
$sid = trim((string)($_POST['student_id'] ?? ''));
$st = $sid !== '' ? fa_student($con, $sid) : null;
if (!$st) $out(['ok' => false, 'message' => 'Student not found.'], 404);
$by = (string)($associatenumber ?? $_SESSION['aid']);
$mon = fn($ym) => date('M Y', strtotime($ym . '-01'));

if ($action === 'check' || $action === 'mark') {
    $admTo = !empty($_POST['move_admission']) ? trim((string)($_POST['admission_to'] ?? '')) : null;
    $c = fa_check($con, $st, trim((string)($_POST['from'] ?? '')), trim((string)($_POST['to'] ?? '')), $admTo);
    if (!$c['ok']) $out(['ok' => false, 'message' => $c['why']]);
    $summary = [
        'months' => array_map($mon, $c['months']),
        'skipped' => array_map($mon, $c['skipped']),
        'admission' => array_map(fn($ym, $a) => ['month' => $mon($ym), 'ym' => $ym, 'amount' => $a], array_keys($c['adm']), $c['adm']),
        'admission_to' => $c['adm_to'] ? $mon($c['adm_to']) : null,
        'warnings' => $c['warnings'],
        'monthly' => round($c['monthly'], 2), 'carry' => round($c['carry'], 2),
        'parts' => array_map(fn($k, $x) => ['key' => $k, 'label' => $x['label'], 'total' => round($x['total'], 2),
                                            'months' => implode(', ', array_map(fn($m, $a) => date('M', strtotime($m . '-01')) . ' ₹' . number_format($a, 0), array_keys($x['months']), $x['months']))],
                             array_keys($c['parts']), $c['parts']),
        'concessions' => array_map(fn($x) => ['id' => (int)$x['id'], 'month' => $mon($x['ym']), 'amount' => (float)$x['amount'], 'reason' => $x['reason'],
                                              'fee' => $x['fee_cat'] ?: 'General', 'keys' => $x['fee_cat'] === 'Admission Fee' ? ['adm'] : ['fs:' . $x['fee_cat'], 'ssf:' . $x['fee_cat']]], $c['concessions']),
    ];
    if ($action === 'check') $out(['ok' => true] + $summary);
    $reason = trim((string)($_POST['reason'] ?? ''));
    if (mb_strlen($reason) < 3) $out(['ok' => false, 'message' => 'Please write a short reason (for example "Went to the village, came back in June").']);
    if (mb_strlen($reason) > 300) $reason = mb_substr($reason, 0, 300);
    if ($c['warnings'] && empty($_POST['confirm'])) $out(['ok' => false, 'need_confirm' => true] + $summary);
    pg_query($con, 'BEGIN');
    try {
        // fees kept due (only the ones these months really have); everything else is waived
        $keep = array_values(array_intersect(array_map('strval', (array)($_POST['keep'] ?? [])), array_keys($c['parts'])));
        $zeroed = fa_insert($con, $sid, $c['months'], $c['adm'], $c['adm_to'], $reason, $by, $keep);
        pg_query($con, 'COMMIT');
    } catch (Throwable $e) {
        pg_query($con, 'ROLLBACK');
        $out(['ok' => false, 'message' => 'Could not save: ' . $e->getMessage()]);
    }
    $msg = implode(', ', $summary['months']) . ' marked away.';
    if ($c['adm'] && $c['adm_to']) $msg .= ' Admission fee moved to ' . $summary['admission_to'] . '.';
    if ($zeroed) $msg .= ' ' . count($zeroed) . ' concession entr' . (count($zeroed) === 1 ? 'y' : 'ies') . ' set to ₹0.';
    if ($keep) $msg .= ' Kept due: ' . implode(', ', array_map(fn($k) => $c['parts'][$k]['label'], $keep)) . '.';
    $out(['ok' => true, 'message' => $msg]);
}

if ($action === 'remove') {
    pg_query($con, 'BEGIN');
    try {
        $done = fa_remove($con, (int)($_POST['id'] ?? 0), $by, $sid);
        pg_query($con, 'COMMIT');
        $out(['ok' => true, 'message' => ucfirst($done) . '.']);
    } catch (Throwable $e) {
        pg_query($con, 'ROLLBACK');
        $out(['ok' => false, 'message' => 'Could not remove: ' . $e->getMessage() . '.']);
    }
}
$out(['ok' => false, 'message' => 'Unknown action.'], 400);
