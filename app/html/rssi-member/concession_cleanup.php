<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/fee_ledger.php";
require_once __DIR__ . "/../../util/fee_away_util.php";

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
// How to read a concession (chosen on the page):
//   adm=1  the admission fee may also be waived (rare); by default only the monthly fee is waived, so a concession in a
//          month counts as too big once it is more than that month's fee without the admission fee
//   dir    where the extra goes: 'earlier' = earlier unpaid months first, then the following months;
//          'later' = the following months first (e.g. ₹400 in April for April and May), then earlier unpaid months
$OPT = ['adm' => ($_GET['adm'] ?? '') === '1', 'dir' => ($_GET['dir'] ?? '') === 'later' ? 'later' : 'earlier'];
// Academic year shown (April–March); only that year's data is loaded, which keeps the page fast
$ayNow = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$AY = preg_match('/^(\d{4})-(\d{4})$/', $_GET['ay'] ?? '', $mm) && (int)$mm[2] === (int)$mm[1] + 1 && (int)$mm[1] <= $ayNow ? (int)$mm[1] : $ayNow;
$ayFromYm = $AY . '-04';
$ayToYm = min(($AY + 1) . '-03', date('Y-m'));
$ayYears = range($ayNow, max($ayNow - 4, 2023));
$keepQs = function (array $extra = []) {
    $q = array_filter(array_merge(['status' => in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? $_GET['status'] : null,
        'adm' => ($_GET['adm'] ?? '') === '1' ? '1' : null, 'dir' => ($_GET['dir'] ?? '') === 'later' ? 'later' : null,
        'ay' => preg_match('/^\d{4}-\d{4}$/', $_GET['ay'] ?? '') ? $_GET['ay'] : null], $extra), fn($v) => $v !== null);
    return $q ? '?' . http_build_query($q) : '';
};
/** The part of a month's fee a concession may waive (its own fee, old dues left out; admission only when allowed). */
function cc_waivable(array $mo, array $opt): float
{
    return $mo['base'] + $mo['ssf'] - $mo['ssf_carry'] - ($opt['adm'] ? 0 : $mo['admission']);
}
/** Admission-fee concessions of a month (category "Admission Fee"). */
function cc_adm_conc(array $mo): float
{
    $a = 0.0;
    foreach ($mo['concession_items'] ?? [] as $c) if (($c['fee_cat'] ?? '') === 'Admission Fee') $a += (float)$c['amount'];
    return $a;
}
/**
 * The concession of a month measured against cc_waivable(): when the admission fee is not waivable here, a concession
 * marked "Admission Fee" is a proper admission waiver – it counts only for what is more than the admission fee.
 */
function cc_conc(array $mo, array $opt): float
{
    if ($opt['adm']) return $mo['concession'];
    $a = cc_adm_conc($mo);
    return $mo['concession'] - $a + max(0, $a - $mo['admission']);
}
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
function cc_plan($con, array $st, string $ym, array $opt = ['adm' => true, 'dir' => 'earlier'], ?array $d = null): array
{
    $sid = $st['student_id'];
    $d = $d ?? fl_load($con, [$sid]);
    $mo = fl_month($d, $st, $ym);
    $fee = cc_waivable($mo, $opt);
    $excess = round(cc_conc($mo, $opt) - $fee, 2);
    if ($excess <= 0.5) return ['ok' => false, 'why' => 'Already fine.', 'excess' => 0];

    // entries that can move: those for this month only (not repeating ones like a monthly concession), largest first
    $first = $ym . '-01';
    $last = date('Y-m-t', strtotime($first));
    $cands = [];
    // a proper admission-fee waiver (category Admission Fee, not more than the admission fee) is left where it is
    $admCatId = fa_admission_cat($con);
    $keepAdm = !$opt['adm'] && cc_adm_conc($mo) <= $mo['admission'] + 0.5;
    foreach (cc_entries($con, $sid) as $e) {
        if ($e['ef'] < $first || $e['eu'] > $last || $e['amount'] <= 0.009) continue;
        if ($keepAdm && $admCatId !== null && (int)$e['category_id'] === $admCatId) continue;
        $cands[] = $e;
    }
    usort($cands, fn($a, $b) => [$b['amount'], $a['id']] <=> [$a['amount'], $b['id']]);
    $pool = array_sum(array_map(fn($e) => (float)$e['amount'], $cands));
    if (!$cands || $pool + 0.01 < $excess) return ['ok' => false, 'why' => 'The entries for this month only are not big enough to move. Please fix it by hand in Concession list.', 'excess' => $excess];
    $lump = $cands[0];

    // what was unpaid in each earlier month on the 1st of this month (payments matched to the oldest month first)
    $start = fl_carry_start($ym);
    $earlier = $start < $ym ? fl_month_range($start, fl_add_months($ym, -1)) : [];
    $bal = []; $room = []; $cap = [];
    $doaYm = date('Y-m', strtotime($st['doa']));
    foreach ($earlier as $m) {
        if ($m < $doaYm) continue;
        $x = fl_month($d, $st, $m);
        if (!$x['plan']) continue;
        $own = $x['base'] + $x['ssf'] - $x['ssf_carry'] - $x['concession'];
        $bal[$m] = max(0, $own);
        $cap[$m] = max(0, cc_waivable($x, $opt) - cc_conc($x, $opt));   // most that may be waived (no admission fee unless allowed)
        $room[$m] = max(0, $x['base'] + $x['ssf'] - cc_conc($x, $opt) - ($opt['adm'] ? 0 : $x['admission']));   // incl. old dues, for anything left over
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
    foreach ($bal as $m => $b) $bal[$m] = min($b, $cap[$m] ?? 0);   // never waive an admission fee unless allowed

    // the following months the student did not pay for (no fee payment recorded for that month), one after another
    $later = [];
    $lastYm = date('Y-m');
    for ($m = fl_add_months($ym, 1); $m <= $lastYm; $m = fl_add_months($m, 1)) {
        $x = fl_month($d, $st, $m);
        if (!$x['plan'] || $x['core_paid'] > 0.001) break;
        $w = max(0, cc_waivable($x, $opt) - cc_conc($x, $opt));
        if ($w > 0.001) $later[$m] = $w;
    }

    $left = $pool; $moves = []; $moved = 0.0;
    // earlier unpaid months: fill them – oldest first – with as much as they need (the entry was meant to write them off)
    $useEarlier = function () use (&$bal, &$room, &$moves, &$left, &$moved) {
        foreach ($bal as $m => $b) {
            if ($left <= 0.001) break;
            $use = min($b, $left);
            if ($use > 0.001) { $moves[$m] = ($moves[$m] ?? 0) + $use; $left -= $use; $moved += $use; $room[$m] -= $use; $bal[$m] -= $use; }
        }
    };
    // following unpaid months: only what is still more than this month's fee
    $useLater = function () use (&$later, &$moves, &$left, &$moved, $excess) {
        foreach ($later as $m => $w) {
            if ($left <= 0.001 || $moved + 0.001 >= $excess) break;
            $use = min($w, $left, $excess - $moved);
            if ($use > 0.001) { $moves[$m] = ($moves[$m] ?? 0) + $use; $left -= $use; $moved += $use; $later[$m] -= $use; }
        }
    };
    if ($opt['dir'] === 'later') { $useLater(); if ($moved + 0.001 < $excess) $useEarlier(); }
    else { $useEarlier(); $useLater(); }
    // still more than this month's fee? put the rest on the old dues of the earliest months
    foreach ($room as $m => $r) {
        if ($moved + 0.001 >= $excess) break;
        $use = min(max(0, $r), $excess - $moved);
        if ($use > 0.001) { $moves[$m] = ($moves[$m] ?? 0) + $use; $moved += $use; }
    }
    if ($moved + 0.5 < $excess) return ['ok' => false, 'why' => 'Only ' . number_format($moved, 0) . ' of the extra ' . number_format($excess, 0) . ' matches unpaid months' . ($opt['adm'] ? '' : ' (admission fee not waived)') . '. Please fix it by hand in Concession list.', 'excess' => $excess];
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
    return ['ok' => true, 'excess' => $excess, 'move' => round($moved, 2), 'fee' => $fee, 'concession' => cc_conc($mo, $opt), 'lump' => $lump, 'moves' => $moves, 'parts' => $parts];
}

// ---------------------------------------------------------------- Cases
$students = [];
$r = pg_query_params($con, "SELECT DISTINCT s.student_id, s.studentname, s.class, s.doa::text AS doa, s.filterstatus
                     FROM student_concessions c JOIN rssimyprofile_student s ON s.student_id = c.student_id
                     WHERE c.effective_from <= $2::date AND COALESCE(c.effective_until, '9999-12-31') >= $1::date
                     ORDER BY s.studentname", [$ayFromYm . '-01', date('Y-m-t', strtotime($ayToYm . '-01'))]);
while ($r && ($x = pg_fetch_assoc($r))) $students[$x['student_id']] = $x;

$cases = [];
$toYm = $ayToYm;
$fromYm = max(substr(FL_SCORE_FROM, 0, 7), $ayFromYm);
$d = null;
if ($students) {
    $d = fl_load($con, array_keys($students));
    foreach ($students as $sid => $st) {
        $doaYm = date('Y-m', strtotime($st['doa']));
        foreach (fl_month_range(max($fromYm, $doaYm), $toYm) as $ym) {
            $mo = fl_month($d, $st, $ym);
            if ($mo['plan'] && cc_conc($mo, $OPT) > cc_waivable($mo, $OPT) + 0.5) $cases[$sid . '|' . $ym] = ['st' => $st, 'ym' => $ym];
        }
    }
}

// ---------------------------------------------------------------- Months waived in full → away months
// A month whose monthly fee was waived in full by its own concession usually means the child was away. Marking it away
// (student_away_months) removes those concessions, keeps the dues the same, takes the month out of the payment habit and
// can move this year's admission fee to the month the child came back. Consecutive months are shown as one row.
$awayOn = fl_has_away($con);
$admCat = $awayOn ? fa_admission_cat($con) : null;
$entryCache = [];
$ccEntries = function (string $sid) use ($con, &$entryCache) { return $entryCache[$sid] ??= cc_entries($con, $sid); };
/** Spells (runs of consecutive waived months) of one student in the year: key => row. */
$awaySpells = function (array $st, array $d) use ($con, $ccEntries, $admCat, $fromYm, $toYm, $cases): array {
    $sid = $st['student_id'];
    $doaYm = date('Y-m', strtotime($st['doa']));
    $out = []; $run = null;
    $flush = function () use (&$run, &$out, $sid) {
        if ($run) $out[$sid . '|' . $run['from'] . '|' . $run['to']] = $run;
        $run = null;
    };
    foreach (fl_month_range(max($fromYm, $doaYm), $toYm) as $ym) {
        $mo = fl_month($d, $st, $ym);
        $w = isset($cases[$sid . '|' . $ym]) ? null : fa_waived($mo);
        if (!$w) { $flush(); continue; }
        $plan = fa_away_plan($mo, $ccEntries($sid), $admCat);
        if (!empty($plan['skip'])) { $flush(); continue; }             // e.g. a full scholarship: not an away month
        if (!$run) $run = ['st' => $st, 'from' => $ym, 'to' => $ym, 'months' => [], 'ok' => true, 'why' => [], 'adm' => [], 'adm_waived' => false, 'waived' => 0.0, 'reasons' => []];
        $run['to'] = $ym;
        $run['months'][$ym] = $plan;
        $run['waived'] += $w[1];
        if (!$plan['ok']) { $run['ok'] = false; $run['why'][] = date('M Y', strtotime($ym . '-01')) . ': ' . $plan['why']; }
        else {
            if ($mo['admission'] > 0.5) { if ($plan['adm_waived']) $run['adm_waived'] = true; else $run['adm'][$ym] = $mo['admission']; }
            foreach (array_merge($plan['delete'], array_map(fn($x) => $x[0], $plan['modify'])) as $e) if (trim((string)$e['reason']) !== '') $run['reasons'][trim((string)$e['reason'])] = 1;
        }
    }
    $flush();
    foreach ($out as &$r) $r['back'] = fl_add_months($r['to'], 1);   // first month back
    return $out;
};
$awayRows = [];
if ($awayOn && $students && $d) foreach ($students as $sid => $st) $awayRows += $awaySpells($st, $d);

if ($awayOn && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'away_apply') {
    $msg = [[], []];
    $keys = array_values(array_intersect((array)($_POST['spells'] ?? []), array_keys($awayRows)));
    if (!$keys) $msg[1][] = 'Tick at least one row to mark away.';
    $moveAdm = (array)($_POST['move_adm'] ?? []);
    foreach ($keys as $key) {
        $st = $awayRows[$key]['st'];
        $label = $st['studentname'] . ' · ' . $mon($awayRows[$key]['from']) . ($awayRows[$key]['from'] !== $awayRows[$key]['to'] ? ' – ' . $mon($awayRows[$key]['to']) : '');
        $entryCache = [];                                   // fresh data: an earlier row in this run may have changed it
        $fresh = $awaySpells($st, fl_load($con, [$st['student_id']]));
        $sp = $fresh[$key] ?? null;
        if (!$sp || !$sp['ok']) { $msg[1][] = $label . ': ' . ($sp ? implode(' ', $sp['why']) : 'no longer waived in full'); continue; }
        $admTo = (!empty($moveAdm[$key]) && $sp['adm'] && !$sp['adm_waived']) ? $sp['back'] : null;
        $reason = mb_substr('Concession check: fee waived in full' . ($sp['reasons'] ? ' (' . implode('; ', array_keys($sp['reasons'])) . ')' : ''), 0, 300);
        pg_query($con, 'BEGIN');
        try {
            foreach ($sp['months'] as $ym => $plan) {
                $undo = fa_away_apply_plan($con, $plan, (string)$associatenumber);
                // keep_due '[]': the whole month was waived, so nothing is kept due
                $kc = fl_has_away_keep($con);
                $ok = @pg_query_params($con, "INSERT INTO student_away_months (student_id, ym, admission_to, reason, source, undo_data, created_by" . ($kc ? ', keep_due' : '') . ")
                                              VALUES ($1, $2, $3, $4, 'cleanup', $5::jsonb, $6" . ($kc ? ", '[]'::jsonb" : '') . ")",
                    [$st['student_id'], $ym, ($admTo && isset($sp['adm'][$ym])) ? $admTo : null, $reason, json_encode($undo), (string)$associatenumber]);
                if (!$ok) throw new Exception(pg_last_error($con));
            }
            pg_query($con, 'COMMIT');
            $msg[0][] = $label . ': marked away' . ($admTo ? ', admission fee moved to ' . $mon($admTo) : '') . '.';
        } catch (Throwable $e) {
            pg_query($con, 'ROLLBACK');
            $msg[1][] = $label . ': could not save (' . $e->getMessage() . '). Nothing was changed.';
        }
    }
    $_SESSION['cc_flash'] = $msg;
    header('Location: concession_cleanup.php' . $keepQs() . '#away');
    exit;
}
// marks made here, in this year (undo = remove the mark and put the concessions back)
$awayMade = [];
if ($awayOn) {
    $ar = pg_query_params($con, "SELECT a.id, a.student_id, a.ym, a.admission_to, a.created_at::date::text AS on_date, s.studentname, s.filterstatus
                                 FROM student_away_months a LEFT JOIN rssimyprofile_student s ON s.student_id = a.student_id
                                 WHERE a.source = 'cleanup' AND a.removed_at IS NULL AND a.ym BETWEEN $1 AND $2
                                 ORDER BY s.studentname, a.ym", [$ayFromYm, ($AY + 1) . '-03']);
    while ($ar && ($x = pg_fetch_assoc($ar))) $awayMade[(int)$x['id']] = $x;
}
if ($awayOn && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'away_undo') {
    $msg = [[], []];
    $ids = array_values(array_intersect(array_map('intval', (array)($_POST['away_ids'] ?? [])), array_keys($awayMade)));
    if (!$ids) $msg[1][] = 'Tick the months you want to put back.';
    foreach ($ids as $id) {
        $x = $awayMade[$id];
        pg_query($con, 'BEGIN');
        try {
            $done = fa_remove($con, $id, (string)$associatenumber);
            pg_query($con, 'COMMIT');
            $msg[0][] = ($x['studentname'] ?: $x['student_id']) . ': ' . $done . '.';
        } catch (Throwable $e) {
            pg_query($con, 'ROLLBACK');
            $msg[1][] = ($x['studentname'] ?: $x['student_id']) . ' · ' . $mon($x['ym']) . ': could not undo (' . $e->getMessage() . ').';
        }
    }
    $_SESSION['cc_flash'] = $msg;
    header('Location: concession_cleanup.php' . $keepQs() . '#away');
    exit;
}

// ---------------------------------------------------------------- Fixed earlier (can be undone)
// A fix leaves: the large entry (with its old values in concession_history) and new entries whose reason starts
// "Dues waived (moved from concession #ID of ...)". Undo puts the large entry back as it was and removes those new entries.
$fixes = [];
$fxRows = pg_fetch_all(pg_query_params($con, "SELECT l.id, l.student_id, s.studentname, s.filterstatus, l.concession_amount::float AS amount, l.concession_category AS cat,
                            TO_CHAR(l.effective_from, 'Mon YYYY') AS mon, l.effective_from::date::text AS ef, l.reason
                     FROM student_concessions l LEFT JOIN rssimyprofile_student s ON s.student_id = l.student_id
                     WHERE l.reason LIKE '%moved to earlier months as non-billable on %'
                       AND l.effective_from <= $2::date AND COALESCE(l.effective_until, l.effective_from) >= $1::date
                     ORDER BY s.studentname, l.id", [$ayFromYm . '-01', (($AY + 1) . '-03-31')])) ?: [];
$fxIds = array_map(fn($x) => (int)$x['id'], $fxRows);
$fxBefore = []; $fxMoved = [];
if ($fxIds) {
    $arr = '{' . implode(',', $fxIds) . '}';
    if ($hasHistory) {
        $hr = pg_query_params($con, "SELECT DISTINCT ON (concession_id) concession_id, old_values FROM concession_history
                                     WHERE concession_id = ANY($1::int[]) AND action = 'modified'
                                       AND new_values->>'reason' LIKE '%moved to earlier months as non-billable%'
                                       AND COALESCE(old_values->>'reason', '') NOT LIKE '%moved to earlier months as non-billable%'
                                     ORDER BY concession_id, changed_at DESC, id DESC", [$arr]);
        while ($hr && ($y = pg_fetch_assoc($hr))) $fxBefore[(int)$y['concession_id']] = json_decode((string)$y['old_values'], true);
    }
    $mr = pg_query_params($con, "SELECT (substring(reason from 'moved from concession #([0-9]+) of'))::int AS lid, TO_CHAR(effective_from, 'Mon YYYY') AS mon, concession_amount::float AS amount
                                 FROM student_concessions WHERE student_id = ANY($1::text[]) AND reason LIKE 'Dues waived (moved from concession #%' ORDER BY effective_from",
        ['{' . implode(',', array_map(fn($x) => '"' . str_replace('"', '', $x['student_id']) . '"', $fxRows)) . '}']);
    while ($mr && ($y = pg_fetch_assoc($mr))) $fxMoved[(int)$y['lid']][] = $y;
}
foreach ($fxRows as $x) {
    $lid = (int)$x['id'];
    $before = $fxBefore[$lid] ?? null;
    // moved in full: the entry itself was turned into the first month's non-billable entry (its month changed)
    $full = $before && substr((string)$before['effective_from'], 0, 7) !== substr($x['ef'], 0, 7);
    $moved = []; $total = 0.0;
    if ($full) { $moved[] = $x['mon'] . ' ₹' . number_format($x['amount'], 0); $total += $x['amount']; }
    foreach ($fxMoved[$lid] ?? [] as $y) { $moved[] = $y['mon'] . ' ₹' . number_format($y['amount'], 0); $total += $y['amount']; }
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
    header('Location: concession_cleanup.php' . $keepQs());   // keep the filter and the options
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
        $p = cc_plan($con, $st, $ym, $OPT);   // fresh data: an earlier fix in this run may have changed it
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
    header('Location: concession_cleanup.php' . $keepQs());   // keep the filter and the options
    exit;
}
[$done, $fail] = $_SESSION['cc_flash'] ?? [[], []];
unset($_SESSION['cc_flash']);

// plans for the preview
$plans = [];
foreach ($cases as $key => $c) $plans[$key] = cc_plan($con, $c['st'], $c['ym'], $OPT, $d);   // reuse the data loaded once
// Student status filter (only changes what is shown; fixing and undoing still check everything)
$stFilter = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? $_GET['status'] : 'all';
$isActiveSt = fn($st) => trim((string)$st) === '' || strcasecmp((string)$st, 'Active') === 0;
$stCount = ['all' => count($cases), 'active' => 0, 'inactive' => 0];
foreach ($cases as $c) $stCount[$isActiveSt($c['st']['filterstatus'] ?? '') ? 'active' : 'inactive']++;
if ($stFilter !== 'all') {
    $keep = fn($st) => $isActiveSt($st) === ($stFilter === 'active');
    $cases = array_filter($cases, fn($c) => $keep($c['st']['filterstatus'] ?? ''));
    $plans = array_intersect_key($plans, $cases);
    $fixes = array_filter($fixes, fn($fx) => $keep($fx['status'] ?? ''));
    $awayRows = array_filter($awayRows, fn($r) => $keep($r['st']['filterstatus'] ?? ''));
    $awayMade = array_filter($awayMade, fn($x) => $keep($x['filterstatus'] ?? ''));
}
$awayFixable = count(array_filter($awayRows, fn($r) => $r['ok']));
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
                <b>Fix</b> moves the month-only entries into <b>Non-billable adjustments</b> on the oldest months that were still unpaid at the time, as much as those months need; only what is left stays in the month.
                The student's total concession and total dues stay the same; each month just shows its own part, so the payment history and the payment habit agree.
                Nothing changes until you tick cases and press <b>Fix selected</b>.
            </div>

            <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                <span class="cc-sub fw-semibold">Student status:</span>
                <?php foreach (['all' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'] as $k => $t): ?>
                    <a href="<?= $h($keepQs(['status' => $k === 'all' ? null : $k])) ?: '?' ?>" class="btn btn-sm <?= $stFilter === $k ? 'btn-primary text-white' : 'btn-light' ?>" style="border-radius:999px"><?= $t ?> <span class="opacity-75">(<?= $stCount[$k] ?>)</span></a>
                <?php endforeach; ?>
            </div>

            <form method="get" class="cc-card p-3 mb-3 d-flex flex-wrap gap-4 align-items-center">
                <?php if (in_array($_GET['status'] ?? '', ['active', 'inactive'], true)): ?><input type="hidden" name="status" value="<?= $h($_GET['status']) ?>"><?php endif; ?>
                <div><div class="cc-sub fw-semibold mb-1">Academic year</div>
                    <select name="ay" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                        <?php foreach ($ayYears as $y): ?><option value="<?= $y . '-' . ($y + 1) ?>" <?= $y === $AY ? 'selected' : '' ?>><?= $y . '-' . ($y + 1) ?> (Apr–Mar)</option><?php endforeach; ?>
                    </select>
                    <div class="cc-sub">Only this year's months are checked.</div></div>
                <div><div class="cc-sub fw-semibold mb-1">Admission fee</div>
                    <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="adm" value="1" <?= $OPT['adm'] ? 'checked' : '' ?> onchange="this.form.submit()"> Concessions may also waive the admission fee <span class="cc-sub">(rare)</span></label>
                    <div class="cc-sub">Off: only the monthly fee is waived, e.g. ₹400 in April = ₹200 April + ₹200 May.</div></div>
                <div><div class="cc-sub fw-semibold mb-1">Where the extra goes</div>
                    <select name="dir" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                        <option value="earlier" <?= $OPT['dir'] === 'earlier' ? 'selected' : '' ?>>Earlier unpaid months first, then the following months</option>
                        <option value="later" <?= $OPT['dir'] === 'later' ? 'selected' : '' ?>>The following months first, then earlier unpaid months</option>
                    </select>
                    <div class="cc-sub">"Following months" = the months right after it with no fee paid for them (stops at the first paid month).</div></div>
                <noscript><button class="btn btn-sm btn-primary">Show</button></noscript>
            </form>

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

            <?php if ($awayOn): ?>
                <form method="post" class="cc-card mt-3" id="away" onsubmit="const n = document.querySelectorAll('.cc-away-pick:checked').length; if (!n) { alert('Tick the rows you want to mark away.'); return false; } return confirm('Mark ' + n + ' selected row(s) away? Their waiver concessions are set to ₹0 (undo puts them back); dues stay the same.');">
                    <input type="hidden" name="action" value="away_apply">
                    <div class="cc-bar">
                        <div><b>Months waived in full → mark as away</b>
                            <div class="cc-sub">A month whose monthly fee was waived in full by its own concession usually means the child was not coming. Marking it <b>away</b> sets that concession to ₹0 (undo puts it back), takes the month out of the payment habit and keeps the dues the same.
                                If April is one of them you can move this year's admission fee to the month the child came back. Repeating concessions (e.g. a full scholarship) are not listed.</div></div>
                        <?php if ($awayFixable): ?>
                            <div class="d-flex gap-2 flex-shrink-0"><label class="form-check m-0"><input type="checkbox" class="form-check-input" id="ccAwayAll"> Select all</label>
                                <button class="btn btn-dark btn-sm" type="submit"><i class="bi bi-house-dash"></i> Mark selected away</button></div>
                        <?php endif; ?>
                    </div>
                    <?php if (!$awayRows): ?>
                        <div class="rm-empty py-4"><i class="bi bi-check2-circle"></i>No month in <?= $AY ?>-<?= $AY + 1 ?> is waived in full.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="cc-table">
                                <thead><tr><th style="width:36px"></th><th>Student</th><th>Months</th><th class="text-end">Waived</th><th>Concessions set to ₹0</th><th>Admission fee</th></tr></thead>
                                <tbody>
                                    <?php foreach ($awayRows as $key => $r): ?>
                                        <tr>
                                            <td><?php if ($r['ok']): ?><input type="checkbox" class="form-check-input cc-away-pick" name="spells[]" value="<?= $h($key) ?>"><?php endif; ?></td>
                                            <td><b><?= $h($r['st']['studentname']) ?></b><?= $stPill($r['st']['filterstatus'] ?? '') ?><div class="cc-sub"><?= $h($r['st']['student_id']) ?> · Class <?= $h($r['st']['class']) ?></div></td>
                                            <td style="white-space:nowrap"><?= $h($mon($r['from'])) ?><?= $r['from'] !== $r['to'] ? ' – ' . $h($mon($r['to'])) : '' ?><div class="cc-sub"><?= count($r['months']) ?> month<?= count($r['months']) === 1 ? '' : 's' ?></div></td>
                                            <td class="text-end"><?= $rs($r['waived']) ?></td>
                                            <td>
                                                <?php if ($r['ok']): ?>
                                                    <?php foreach ($r['months'] as $ym => $pl): foreach ($pl['delete'] as $e): ?><span class="cc-move" title="<?= $h($e['reason']) ?>"><?= $h(date('M', strtotime($ym . '-01'))) ?> #<?= (int)$e['id'] ?> <?= $rs($e['amount']) ?></span><?php endforeach; foreach ($pl['modify'] as [$e, $amt]): ?><span class="cc-move" style="background:#fef7e0;color:#8a5a00" title="Kept as an admission-fee concession">#<?= (int)$e['id'] ?> → <?= $rs($amt) ?> admission</span><?php endforeach; endforeach; ?>
                                                    <?php if ($r['reasons']): ?><div class="cc-sub"><?= $h(mb_strimwidth(implode('; ', array_keys($r['reasons'])), 0, 120, '…')) ?></div><?php endif; ?>
                                                <?php else: ?>
                                                    <span class="text-danger small"><?= $h(implode(' ', $r['why'])) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!$r['ok']): ?>
                                                <?php elseif ($r['adm_waived']): ?><span class="cc-sub">Waived too – stays waived</span>
                                                <?php elseif ($r['adm']): ?>
                                                    <label class="form-check mb-0 small"><input class="form-check-input" type="checkbox" name="move_adm[<?= $h($key) ?>]" value="1" checked> Move <?= $rs(array_sum($r['adm'])) ?> (<?= $h(implode(', ', array_map($mon, array_keys($r['adm'])))) ?>) to <b><?= $h($mon($r['back'])) ?></b></label>
                                                    <div class="cc-sub">Not ticked: stays due in <?= $h(implode(', ', array_map($mon, array_keys($r['adm'])))) ?>.</div>
                                                <?php else: ?><span class="cc-sub">–</span><?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </form>

                <?php if ($awayMade): ?>
                    <div class="cc-card mt-3">
                        <div class="cc-bar"><div><b>Marked away here</b> <span class="cc-sub">· undo removes the away mark and puts the concessions back (the admission fee goes back to its month)</span></div>
                            <form method="post" id="ccAwayUndo" class="d-flex align-items-center gap-3" onsubmit="const n = document.querySelectorAll('.cc-awu-pick:checked').length; if (!n) { alert('Tick the months you want to put back.'); return false; } return confirm('Undo ' + n + ' away month(s)? The concessions are put back as they were.');">
                                <input type="hidden" name="action" value="away_undo">
                                <label class="form-check mb-0 small"><input class="form-check-input" type="checkbox" id="ccAwuAll"> Select all</label>
                                <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Undo selected</button>
                            </form></div>
                        <div class="table-responsive">
                            <table class="cc-table">
                                <thead><tr><th style="width:36px"></th><th>Student</th><th>Month</th><th>Admission fee</th><th>Marked on</th></tr></thead>
                                <tbody>
                                    <?php foreach ($awayMade as $id => $x): ?>
                                        <tr>
                                            <td><input type="checkbox" class="form-check-input cc-awu-pick" name="away_ids[]" value="<?= (int)$id ?>" form="ccAwayUndo" aria-label="Select this month"></td>
                                            <td><b><?= $h($x['studentname'] ?: $x['student_id']) ?></b><?= $stPill($x['filterstatus'] ?? '') ?><div class="cc-sub"><?= $h($x['student_id']) ?></div></td>
                                            <td><?= $h($mon($x['ym'])) ?></td>
                                            <td><?= $x['admission_to'] ? 'Moved to ' . $h($mon($x['admission_to'])) : '<span class="cc-sub">–</span>' ?></td>
                                            <td class="cc-sub"><?= $h(date('d M Y', strtotime($x['on_date']))) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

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
        [['ccAwayAll', '.cc-away-pick'], ['ccAwuAll', '.cc-awu-pick']].forEach(function (x) {
            const a = document.getElementById(x[0]);
            if (a) a.addEventListener('change', () => document.querySelectorAll(x[1]).forEach(c => { c.checked = a.checked; }));
        });
        const all = document.getElementById('ccAll');
        if (all) all.addEventListener('change', () => document.querySelectorAll('.cc-pick').forEach(c => { c.checked = all.checked; }));
    </script>
</body>

</html>
