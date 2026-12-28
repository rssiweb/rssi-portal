<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/fee_ledger.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Concession check: finds concessions that are bigger than their month's fee, and fixes them. Safe to run any time.
 * Such a concession was used to write off earlier unpaid months in one go (for example ₹2,800 in July for April–June).
 * The standard way is a Non-billable adjustment on the months being waived. This page:
 *   1. lists every month where concessions are more than the fee (preview, nothing changes);
 *   2. for the cases you tick, moves as much as the earlier unpaid months need (oldest first) into Non-billable entries on those
 *      months, taken from the entries for that month only (largest first; repeating monthly concessions are not touched);
 *      only what is left stays in the month – the total concession stays the same.
 * Admin only. Every changed entry is logged in concession_history.
 */
// Who may use it: Admin, or a role given this page in the Access Panel (an unregistered page stays Admin-only)
require_once __DIR__ . '/config/menu_config.php';
$registered = (function () use ($con) {
    $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['concession_cleanup.php']);
    return $r && pg_num_rows($r) > 0;
})();
if (($role ?? '') !== 'Admin' && !($registered && class_exists('MenuConfig') && MenuConfig::canAccessPage('concession_cleanup.php'))) {
    http_response_code(403);
    exit('You do not have access to this page.');
}

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
// Student status pill (Active / Inactive …; no status on record counts as Active, as elsewhere in the portal)
$stPill = function ($st) use ($h) {
    $st = trim((string)$st) === '' ? 'Active' : (string)$st;
    return ' <span class="rm-pill ' . (strcasecmp($st, 'Active') === 0 ? 'ok' : 'muted') . '" style="font-size:.7rem">' . $h($st) . '</span>';
};
$rs = fn($v) => '₹' . number_format((float)$v, 0);
$mon = fn($ym) => date('M Y', strtotime($ym . '-01'));
$hasHistory = (function () use ($con) {
    $r = pg_query($con, "SELECT to_regclass('concession_history') IS NOT NULL");
    return $r && pg_fetch_result($r, 0, 0) === 't';
})();

/** All concession rows of one student, with ids (fl_load keeps only the fields the ledger needs). */
function cc_entries($con, string $sid): array
{
    $r = pg_query_params($con, "SELECT id, category_id, concession_amount::float AS amount, COALESCE(concession_category, '') AS cat,
                                       effective_from::date::text AS ef, COALESCE(effective_until, '9999-12-31')::date::text AS eu, reason
                                FROM student_concessions WHERE student_id = $1 ORDER BY effective_from, id", [$sid]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/**
 * The plan for one month: which entry to lower and which months get a Non-billable entry.
 * Returns ['ok' => bool, 'why' => text when not ok, 'excess', 'lump' => entry, 'moves' => [ym => amount]].
 */
function cc_plan($con, array $st, string $ym): array
{
    $sid = $st['student_id'];
    $d = fl_load($con, [$sid]);
    $mo = fl_month($d, $st, $ym);
    $fee = $mo['base'] + $mo['ssf'] - $mo['ssf_carry'];
    $excess = round($mo['concession'] - $fee, 2);
    if ($excess <= 0.5) return ['ok' => false, 'why' => 'Already fine.', 'excess' => 0];

    // entries that can move: those for this month only (not repeating ones like a monthly concession), largest first
    $first = $ym . '-01';
    $last = date('Y-m-t', strtotime($first));
    $cands = [];
    foreach (cc_entries($con, $sid) as $e) {
        if ($e['ef'] < $first || $e['eu'] > $last || $e['amount'] <= 0.009) continue;
        $cands[] = $e;
    }
    usort($cands, fn($a, $b) => [$b['amount'], $a['id']] <=> [$a['amount'], $b['id']]);
    $pool = array_sum(array_map(fn($e) => (float)$e['amount'], $cands));
    if (!$cands || $pool + 0.01 < $excess) return ['ok' => false, 'why' => 'The entries for this month only are not big enough to move. Please fix it by hand in Concession list.', 'excess' => $excess];
    $lump = $cands[0];

    // what was unpaid in each earlier month on the 1st of this month (payments matched to the oldest month first)
    $start = fl_carry_start($ym);
    $earlier = $start < $ym ? fl_month_range($start, fl_add_months($ym, -1)) : [];
    $bal = []; $room = [];
    $doaYm = date('Y-m', strtotime($st['doa']));
    foreach ($earlier as $m) {
        if ($m < $doaYm) continue;
        $x = fl_month($d, $st, $m);
        if (!$x['plan']) continue;
        $own = $x['base'] + $x['ssf'] - $x['ssf_carry'] - $x['concession'];
        $bal[$m] = max(0, $own);
        $room[$m] = max(0, $x['base'] + $x['ssf'] - $x['concession']);   // incl. old dues, for anything left over
    }
    $pays = [];
    foreach ($d['pay'][$sid] ?? [] as $p) {
        if (!in_array($p['category_name'], FL_CORE, true) || $p['cd'] >= $first) continue;
        $t = strtotime('1 ' . $p['month'] . ' ' . $p['academic_year']);
        if ($t) $pays[] = [$p['cd'], date('Y-m', $t), (float)$p['amount']];
    }
    usort($pays, fn($a, $b) => $a <=> $b);
    foreach ($pays as [$cd, $lab, $amt]) {
        foreach ($bal as $m => $b) {
            if ($amt <= 0.001) break;
            if ($m > $lab || $b <= 0.001) continue;
            $use = min($b, $amt);
            $bal[$m] -= $use; $room[$m] -= $use; $amt -= $use;
        }
    }
    // The lump was meant to write off earlier unpaid months, so fill those first – oldest first – with as much of the
    // entry as they need (not only the part above this month's fee). Only what is left stays in this month.
    $left = $pool; $moves = [];
    foreach ($bal as $m => $b) {
        if ($left <= 0.001) break;
        $use = min($b, $left);
        if ($use > 0.001) { $moves[$m] = ($moves[$m] ?? 0) + $use; $left -= $use; $room[$m] -= $use; }
    }
    $moved = $pool - $left;
    // still more than this month's fee? put the rest on the old dues of the earliest months
    foreach ($room as $m => $r) {
        if ($moved + 0.001 >= $excess) break;
        $use = min(max(0, $r), $excess - $moved);
        if ($use > 0.001) { $moves[$m] = ($moves[$m] ?? 0) + $use; $moved += $use; }
    }
    if ($moved + 0.5 < $excess) return ['ok' => false, 'why' => 'Only ' . number_format($moved, 0) . ' of the extra ' . number_format($excess, 0) . ' matches unpaid earlier months. Please fix it by hand in Concession list.', 'excess' => $excess];
    ksort($moves);
    $moves = array_map(fn($v) => round($v, 2), $moves);
    // split the moves between the entries: the largest entry takes the oldest months first
    $queue = $moves; $parts = [];
    foreach ($cands as $e) {
        $cap = (float)$e['amount']; $pm = [];
        foreach ($queue as $m => $a) {
            if ($cap <= 0.009) break;
            $use = round(min($a, $cap), 2);
            if ($use <= 0.009) continue;
            $pm[$m] = $use; $cap -= $use; $queue[$m] = round($a - $use, 2);
            if ($queue[$m] <= 0.009) unset($queue[$m]);
        }
        if ($pm) $parts[] = ['lump' => $e, 'move' => round(array_sum($pm), 2), 'moves' => $pm];
        if (!$queue) break;
    }
    return ['ok' => true, 'excess' => $excess, 'move' => round($moved, 2), 'fee' => $fee, 'concession' => $mo['concession'], 'lump' => $lump, 'moves' => $moves, 'parts' => $parts];
}

// ---------------------------------------------------------------- Cases
$students = [];
$r = pg_query($con, "SELECT DISTINCT s.student_id, s.studentname, s.class, s.doa::text AS doa, s.filterstatus
                     FROM student_concessions c JOIN rssimyprofile_student s ON s.student_id = c.student_id
                     ORDER BY s.studentname");
while ($r && ($x = pg_fetch_assoc($r))) $students[$x['student_id']] = $x;

$cases = [];
$toYm = date('Y-m');
$fromYm = substr(FL_SCORE_FROM, 0, 7);
if ($students) {
    $d = fl_load($con, array_keys($students));
    foreach ($students as $sid => $st) {
        $doaYm = date('Y-m', strtotime($st['doa']));
        foreach (fl_over_concession($con, $sid, max($fromYm, $doaYm), $toYm, 0.0, $d) as $o) {
            $cases[$sid . '|' . $o['ym']] = ['st' => $st, 'ym' => $o['ym']];
        }
    }
}

// ---------------------------------------------------------------- Fixed earlier (can be undone)
// A fix leaves: the large entry (with its old values in concession_history) and new entries whose reason starts
// "Dues waived (moved from concession #ID of ...)". Undo puts the large entry back as it was and removes those new entries.
$fixes = [];
$r = pg_query($con, "SELECT l.id, l.student_id, s.studentname, s.filterstatus, l.concession_amount::float AS amount, l.concession_category AS cat,
                            TO_CHAR(l.effective_from, 'Mon YYYY') AS mon, l.effective_from::date::text AS ef, l.reason
                     FROM student_concessions l LEFT JOIN rssimyprofile_student s ON s.student_id = l.student_id
                     WHERE l.reason LIKE '%moved to earlier months as non-billable on %' ORDER BY s.studentname, l.id");
while ($r && ($x = pg_fetch_assoc($r))) {
    $lid = (int)$x['id'];
    $before = null;
    if ($hasHistory) {
        $hr = pg_query_params($con, "SELECT old_values FROM concession_history WHERE concession_id = $1 AND action = 'modified'
                                     AND new_values->>'reason' LIKE '%moved to earlier months as non-billable%'
                                     AND COALESCE(old_values->>'reason', '') NOT LIKE '%moved to earlier months as non-billable%'
                                     ORDER BY changed_at DESC, id DESC LIMIT 1", [$lid]);
        if ($hr && pg_num_rows($hr)) $before = json_decode((string)pg_fetch_result($hr, 0, 0), true);
    }
    // moved in full: the entry itself was turned into the first month's non-billable entry (its month changed)
    $full = $before && substr((string)$before['effective_from'], 0, 7) !== substr($x['ef'], 0, 7);
    $moved = []; $total = 0.0;
    if ($full) { $moved[] = $x['mon'] . ' ₹' . number_format($x['amount'], 0); $total += $x['amount']; }
    $m = pg_query_params($con, "SELECT TO_CHAR(effective_from, 'Mon YYYY') AS mon, concession_amount::float AS amount FROM student_concessions
                                WHERE student_id = $1 AND reason LIKE $2 ORDER BY effective_from", [$x['student_id'], 'Dues waived (moved from concession #' . $lid . ' of %']);
    while ($m && ($y = pg_fetch_assoc($m))) { $moved[] = $y['mon'] . ' ₹' . number_format($y['amount'], 0); $total += $y['amount']; }
    $fixes[$lid] = ['student_id' => $x['student_id'], 'studentname' => $x['studentname'], 'status' => $x['filterstatus'], 'before' => $before, 'full' => $full,
                    'from_month' => $before ? date('M Y', strtotime($before['effective_from'])) : $x['mon'], 'moved' => implode(', ', $moved), 'total' => $total,
                    'extra' => $total - ($full ? $x['amount'] : 0)];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['undo', 'undo_selected'], true)) {
    // one fix, or the ticked fixes in the "Fixed earlier" list (each one in its own transaction)
    $ids = ($_POST['action'] === 'undo_selected')
        ? array_values(array_unique(array_filter(array_map('intval', (array)($_POST['lump_ids'] ?? [])))))
        : [(int)($_POST['lump_id'] ?? 0)];
    $msg = [[], []];
    if (!$ids) $msg[1][] = 'Tick at least one fix to undo.';
    foreach ($ids as $lid) {
    if (!isset($fixes[$lid])) {
        $msg[1][] = 'That fix was not found (already undone?).';
    } else {
        $fx = $fixes[$lid];
        pg_query($con, 'BEGIN');
        try {
            $cur = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1 FOR UPDATE", [$lid]));
            if (!$cur) throw new Exception('the original entry #' . $lid . ' is missing');
            // the values before the fix, from the history row the fix wrote
            $before = $fx['before'];
            if (!$before) {
                if ($fx['full']) throw new Exception('its earlier values are not in the history, so please fix it by hand');
                // no history: put the moved amount back on the entry and take the note off its reason
                $before = $cur;
                $before['concession_amount'] = (float)$cur['concession_amount'] + $fx['extra'];
                $before['reason'] = preg_replace('/ \[[0-9,]+ moved to earlier months as non-billable on [^\]]+\]$/', '', (string)$cur['reason']);
            }
            $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = $1, effective_from = $2, effective_until = $3,
                                                 concession_category = $4, reason = $5, updated_at = NOW() WHERE id = $6",
                [$before['concession_amount'], $before['effective_from'], $before['effective_until'] ?: null, $before['concession_category'], $before['reason'], $lid]);
            if (!$ok) throw new Exception(pg_last_error($con));
            $ok = @pg_query_params($con, "DELETE FROM student_concessions WHERE student_id = $1 AND reason LIKE $2",
                [$fx['student_id'], 'Dues waived (moved from concession #' . $lid . ' of %']);
            if (!$ok) throw new Exception(pg_last_error($con));
            if ($hasHistory) {
                $new = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1", [$lid]));
                $ok = @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                    [$lid, (string)$associatenumber, json_encode($cur), json_encode($new)]);
                if (!$ok) throw new Exception(pg_last_error($con));
            }
            pg_query($con, 'COMMIT');
            $msg[0][] = 'Undone: ' . $fx['studentname'] . ' · entry #' . $lid . ' is back to ₹' . number_format((float)$before['concession_amount'], 0) . ' and the moved entries (' . $fx['moved'] . ') are removed.';
        } catch (Throwable $e) {
            pg_query($con, 'ROLLBACK');
            $msg[1][] = 'Could not undo ' . $fx['studentname'] . ': ' . $e->getMessage() . '. Nothing was changed.';
        }
    }
    }
    $_SESSION['cc_flash'] = $msg;
    header('Location: concession_cleanup.php');
    exit;
}

// ---------------------------------------------------------------- Apply (ticked cases, planned again here – the page is never trusted)
$done = [];
$fail = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply') {
    $keys = array_values(array_intersect((array)($_POST['cases'] ?? []), array_keys($cases)));
    sort($keys);   // a student's earlier month first
    foreach ($keys as $key) {
        ['st' => $st, 'ym' => $ym] = $cases[$key];
        $p = cc_plan($con, $st, $ym);
        if (!$p['ok']) { $fail[] = $st['studentname'] . ' · ' . $mon($ym) . ': ' . $p['why']; continue; }
        pg_query($con, 'BEGIN');
        try {
          foreach ($p['parts'] as $part) {
            $lump = $part['lump'];
            $old = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1 FOR UPDATE", [$lump['id']]));
            $moves = $part['moves'];
            $note = ' [' . number_format($part['move'], 0) . ' moved to earlier months as non-billable on ' . date('d M Y') . ']';
            $newAmt = round($lump['amount'] - $part['move'], 2);
            if ($newAmt <= 0.009) {
                // the whole entry moves: it becomes the non-billable entry of the first month (kept, so its history stays linked)
                $m = array_key_first($moves);
                $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = $1, effective_from = $2, effective_until = $3,
                                                     concession_category = 'non_billable', reason = reason || $4, updated_at = NOW() WHERE id = $5",
                    [$moves[$m], $m . '-01', date('Y-m-t', strtotime($m . '-01')), $note, $lump['id']]);
                unset($moves[$m]);
            } else {
                $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = $1, reason = reason || $2, updated_at = NOW() WHERE id = $3",
                    [$newAmt, $note, $lump['id']]);
            }
            if (!$ok) throw new Exception(pg_last_error($con));
            if ($hasHistory) {
                $new = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1", [$lump['id']]));
                $ok = @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                    [$lump['id'], (string)$associatenumber, json_encode($old), json_encode($new)]);
                if (!$ok) throw new Exception(pg_last_error($con));
            }
            foreach ($moves as $m => $amt) {
                $ok = @pg_query_params($con, "INSERT INTO student_concessions (student_id, category_id, concession_amount, reason, effective_from, effective_until, created_by, concession_category)
                                             VALUES ($1, $2, $3, $4, $5, $6, $7, 'non_billable')",
                    [$st['student_id'], $lump['category_id'], $amt,
                     'Dues waived (moved from concession #' . $lump['id'] . ' of ' . $mon($ym) . ')',
                     $m . '-01', date('Y-m-t', strtotime($m . '-01')), (string)$associatenumber]);
                if (!$ok) throw new Exception(pg_last_error($con));
            }
          }
            pg_query($con, 'COMMIT');
            $done[] = $st['studentname'] . ' · ' . $mon($ym) . ': ' . $rs($p['move']) . ' moved to ' . implode(', ', array_map(fn($m, $a) => $mon($m) . ' ' . $rs($a), array_keys($p['moves']), $p['moves']));
        } catch (Throwable $e) {
            pg_query($con, 'ROLLBACK');
            $fail[] = $st['studentname'] . ' · ' . $mon($ym) . ': could not save (' . $e->getMessage() . ')';
        }
    }
    $_SESSION['cc_flash'] = [$done, $fail];
    header('Location: concession_cleanup.php');
    exit;
}
[$done, $fail] = $_SESSION['cc_flash'] ?? [[], []];
unset($_SESSION['cc_flash']);

// plans for the preview
$plans = [];
foreach ($cases as $key => $c) $plans[$key] = cc_plan($con, $c['st'], $c['ym']);
$fixable = count(array_filter($plans, fn($p) => $p['ok']));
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
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .cc-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .cc-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        .cc-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); }
        .cc-table td { padding: 10px; border-bottom: 1px solid var(--rm-line); vertical-align: top; }
        .cc-table tr > :first-child { padding-left: 16px; }
        .cc-sub { font-size: .78rem; color: var(--rm-sub); }
        .cc-move { display: inline-block; background: #eef3fd; color: #1d4ab0; border-radius: 6px; padding: 1px 7px; font-size: .78rem; margin: 0 4px 3px 0; }
        .cc-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Concession Check</h1>
        </div>

        <section class="section">
            <?php if ($done): ?><div class="alert alert-success"><b>Fixed:</b><ul class="mb-0"><?php foreach ($done as $x): ?><li><?= $h($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <?php if ($fail): ?><div class="alert alert-warning"><b>Not changed:</b><ul class="mb-0"><?php foreach ($fail as $x): ?><li><?= $h($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

            <div class="alert alert-info">
                This page lists every month where concessions are bigger than the month's fee – usually earlier dues written off in one go, for example ₹2,800 in July for April–June.
                Waivers should be added month by month as a Non-billable adjustment; use this page any time to find and fix entries that were not.
                <b>Fix</b> lowers that entry by the extra amount and adds a <b>Non-billable adjustment</b> on the oldest months that were still unpaid at the time.
                The student's total concession and total dues stay the same; each month just shows its own part, so the payment history and the payment habit agree.
                Nothing changes until you tick cases and press <b>Fix selected</b>.
            </div>

            <form method="post" class="cc-card" onsubmit="return confirm('Fix the selected cases? Each one is saved and logged.');">
                <input type="hidden" name="action" value="apply">
                <div class="cc-bar">
                    <div><b><?= count($cases) ?></b> month<?= count($cases) === 1 ? '' : 's' ?> found · <b><?= $fixable ?></b> can be fixed here<?= count($cases) > $fixable ? ' · ' . (count($cases) - $fixable) . ' need a look by hand' : '' ?></div>
                    <?php if ($fixable): ?>
                        <div class="d-flex gap-2"><label class="form-check m-0"><input type="checkbox" class="form-check-input" id="ccAll"> Select all</label>
                            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-check2-all"></i> Fix selected</button></div>
                    <?php endif; ?>
                </div>
                <?php if (!$cases): ?>
                    <div class="rm-empty py-5"><i class="bi bi-check2-circle"></i>No month has a concession bigger than its fee.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="cc-table">
                            <thead><tr><th style="width:36px"></th><th>Student</th><th>Month</th><th class="text-end">Fee</th><th class="text-end">Concessions</th><th class="text-end">Extra</th><th>What the fix does</th></tr></thead>
                            <tbody>
                                <?php foreach ($cases as $key => $c): $p = $plans[$key]; ?>
                                    <tr>
                                        <td><?php if ($p['ok']): ?><input type="checkbox" class="form-check-input cc-pick" name="cases[]" value="<?= $h($key) ?>"><?php endif; ?></td>
                                        <td><b><?= $h($c['st']['studentname']) ?></b><?= $stPill($c['st']['filterstatus'] ?? '') ?><div class="cc-sub"><?= $h($c['st']['student_id']) ?> · Class <?= $h($c['st']['class']) ?></div></td>
                                        <td><?= $h($mon($c['ym'])) ?></td>
                                        <td class="text-end"><?= $p['ok'] ? $rs($p['fee']) : '' ?></td>
                                        <td class="text-end"><?= $p['ok'] ? $rs($p['concession']) : '' ?></td>
                                        <td class="text-end"><b><?= $rs($p['excess']) ?></b></td>
                                        <td>
                                            <?php if ($p['ok']): ?>
                                                <?php foreach ($p['parts'] as $part): ?>
                                                    <div class="cc-sub mb-1">Entry #<?= (int)$part['lump']['id'] ?> (<?= $h($part['lump']['cat'] ?: 'concession') ?>) <?= $rs($part['lump']['amount']) ?> → <?= $part['lump']['amount'] - $part['move'] < 0.01 ? 'becomes the first non-billable entry below' : $rs($part['lump']['amount'] - $part['move']) . ' stays in ' . $h($mon($c['ym'])) ?></div>
                                                    <div class="mb-1"><?php foreach ($part['moves'] as $m => $a): ?><span class="cc-move">Non-billable <?= $h($mon($m)) ?> <?= $rs($a) ?></span><?php endforeach; ?></div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <span class="text-danger small"><?= $h($p['why']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </form>

            <?php if ($fixes): ?>
                <div class="cc-card mt-3">
                    <div class="cc-bar"><div><b>Fixed earlier</b> <span class="cc-sub">· undo puts the large entry back as it was and removes the non-billable entries made from it</span></div>
                        <form method="post" id="ccUndoBulk" class="d-flex align-items-center gap-3" onsubmit="const n = document.querySelectorAll('.cc-undo-pick:checked').length; if (!n) { alert('Tick the fixes you want to undo.'); return false; } return confirm('Undo ' + n + ' selected fix(es)? Each large entry goes back as it was and the non-billable entries made from it are removed.');">
                            <input type="hidden" name="action" value="undo_selected">
                            <label class="form-check mb-0 small"><input class="form-check-input" type="checkbox" id="ccUndoAll"> Select all</label>
                            <button class="btn btn-sm btn-outline-danger" type="submit" id="ccUndoBtn" disabled><i class="bi bi-arrow-counterclockwise"></i> Undo selected (<span id="ccUndoN">0</span>)</button>
                        </form></div>
                    <div class="table-responsive">
                        <table class="cc-table">
                            <thead><tr><th style="width:36px"></th><th>Student</th><th>Moved from</th><th>Non-billable entries made</th><th class="text-end">Total</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($fixes as $lid => $fx): ?>
                                    <tr>
                                        <td><input type="checkbox" class="form-check-input cc-undo-pick" name="lump_ids[]" value="<?= (int)$lid ?>" form="ccUndoBulk" aria-label="Select this fix"></td>
                                        <td><b><?= $h($fx['studentname'] ?: $fx['student_id']) ?></b><?= $stPill($fx['status'] ?? '') ?><div class="cc-sub"><?= $h($fx['student_id']) ?></div></td>
                                        <td>Entry #<?= (int)$lid ?> · <?= $h($fx['from_month']) ?></td>
                                        <td class="cc-sub"><?= $h($fx['moved']) ?></td>
                                        <td class="text-end"><?= $rs($fx['total']) ?></td>
                                        <td class="text-end">
                                            <form method="post" onsubmit="return confirm('Undo this fix for <?= $h(addslashes($fx['studentname'] ?: $fx['student_id'])) ?>? Entry #<?= (int)$lid ?> goes back as it was and the <?= $h($fx['moved']) ?> entries are removed.');">
                                                <input type="hidden" name="action" value="undo"><input type="hidden" name="lump_id" value="<?= (int)$lid ?>">
                                                <button class="btn btn-sm btn-light" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Undo</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const picks = [...document.querySelectorAll('.cc-undo-pick')], all = document.getElementById('ccUndoAll'), btn = document.getElementById('ccUndoBtn');
            if (!all) return;
            const sync = () => { const n = picks.filter(c => c.checked).length; document.getElementById('ccUndoN').textContent = n; btn.disabled = !n; all.checked = n && n === picks.length; };
            picks.forEach(c => c.addEventListener('change', sync));
            all.addEventListener('change', () => { picks.forEach(c => c.checked = all.checked); sync(); });
        })();
        const all = document.getElementById('ccAll');
        if (all) all.addEventListener('change', () => document.querySelectorAll('.cc-pick').forEach(c => { c.checked = all.checked; }));
    </script>
</body>

</html>
