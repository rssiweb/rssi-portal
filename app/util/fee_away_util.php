<?php
/**
 * Away months – months a student was not coming (left without notice and came back later, or joined the session late).
 * Table: student_away_months (migrations/student_away_months.sql). The fee rules live in fee_ledger.php:
 *   an away month has no Monthly Fee / other structured fee and is not scored; earlier dues still carry forward;
 *   the admission fee stays in April / the admission month unless it was moved to the first month back (admission_to).
 * Marks are never deleted: removing one sets removed_at/removed_by, so the history stays.
 * Used by rssi-member/fee_away_api.php (mark / remove from the fee card) and rssi-member/concession_cleanup.php (old waivers).
 */
require_once __DIR__ . '/fee_ledger.php';

/** Who may mark months away: Admin, or anyone who can open Fee collection (fee collectors, Centre Incharge …). */
function fa_can_mark(): bool
{
    global $role;
    if (($role ?? '') === 'Admin') return true;
    if (!class_exists('MenuConfig') && is_file(__DIR__ . '/../html/rssi-member/config/menu_config.php')) {
        require_once __DIR__ . '/../html/rssi-member/config/menu_config.php';
    }
    return class_exists('MenuConfig') && MenuConfig::canAccessPage('fee_collection.php');
}

/** Active and removed marks of one student, newest first, with the names of who marked / removed them. */
function fa_list($con, string $sid): array
{
    if (!fl_has_away($con)) return ['active' => [], 'removed' => []];
    $r = pg_query_params($con, "SELECT a.id, a.ym, a.admission_to, COALESCE(a.reason, '') AS reason, a.source,
                                       a.created_by, COALESCE(m1.fullname, a.created_by) AS created_name, a.created_at::text AS created_at,
                                       a.removed_by, COALESCE(m2.fullname, a.removed_by) AS removed_name, a.removed_at::text AS removed_at,
                                       a.undo_data IS NOT NULL AS has_undo, " . (fl_has_away_keep($con) ? 'a.keep_due::text' : 'NULL::text') . " AS keep_due
                                FROM student_away_months a
                                LEFT JOIN rssimyaccount_members m1 ON m1.associatenumber = a.created_by
                                LEFT JOIN rssimyaccount_members m2 ON m2.associatenumber = a.removed_by
                                WHERE a.student_id = $1 ORDER BY a.ym DESC, a.id DESC", [$sid]);
    $out = ['active' => [], 'removed' => []];
    while ($r && ($x = pg_fetch_assoc($r))) $out[$x['removed_at'] ? 'removed' : 'active'][] = $x;
    return $out;
}

/** Student row in the shape fee_ledger.php needs. */
function fa_student($con, string $sid): ?array
{
    $r = pg_query_params($con, "SELECT student_id, studentname, category, class, doa, contact, filterstatus FROM rssimyprofile_student WHERE student_id = $1", [$sid]);
    $st = $r ? pg_fetch_assoc($r) : null;
    return $st ?: null;
}

/** Months in the list where an admission fee is charged (April / the admission month, with a fee plan): [ym => amount]. */
function fa_admission_months(array $d, array $st, array $months): array
{
    $out = [];
    foreach ($months as $ym) {
        $plan = fl_plan($d['hist'][$st['student_id']] ?? [], $ym . '-01');
        $a = fl_fs_amounts($d, $st, $plan, $ym)[0];
        if ($a > 0) $out[$ym] = $a;
    }
    return $out;
}

/** Concession entries of one student for these months only (one month each), with their fee name. */
function fa_month_concessions($con, string $sid, array $months): array
{
    if (!$months) return [];
    $r = pg_query_params($con, "SELECT c.id, c.category_id, c.concession_amount::float AS amount, COALESCE(c.concession_category, '') AS cat,
                                       COALESCE(c.reason, '') AS reason, COALESCE(fc.category_name, '') AS fee_cat,
                                       TO_CHAR(c.effective_from, 'YYYY-MM') AS ym
                                FROM student_concessions c LEFT JOIN fee_categories fc ON fc.id = c.category_id
                                WHERE c.student_id = $1 AND c.concession_amount > 0
                                  AND TO_CHAR(c.effective_from, 'YYYY-MM') = ANY($2::text[])
                                  AND TO_CHAR(COALESCE(c.effective_until, '9999-12-31'), 'YYYY-MM') = TO_CHAR(c.effective_from, 'YYYY-MM')
                                ORDER BY c.effective_from, c.id", [$sid, fl_pg_array($months)]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/** Is a concession kept (it belongs to the admission fee or to a fee kept due)? */
function fa_con_kept(array $c, array $keep): bool
{
    return $c['fee_cat'] === 'Admission Fee' || in_array('fs:' . $c['fee_cat'], $keep, true) || in_array('ssf:' . $c['fee_cat'], $keep, true);
}

/**
 * Check a request to mark months away. Returns ['ok' => bool, 'why' => text, 'months' => new months to mark,
 * 'skipped' => months already away, 'adm' => [ym => amount] admission months in the range,
 * 'parts' => fees of these months the person can waive or keep due ([key => [label, total, months]]),
 * 'monthly' => monthly fee waived, 'carry' => hand-made old dues in these months (never waived),
 * 'concessions' => month-only concession entries (set to ₹0 unless their fee is kept), 'warnings' => [text]].
 * $admTo: month the admission fee moves to (NULL = it stays where it is).
 */
function fa_check($con, array $st, string $from, string $to, ?string $admTo): array
{
    $re = '/^\d{4}-(0[1-9]|1[0-2])$/';
    $bad = fn($why) => ['ok' => false, 'why' => $why, 'months' => [], 'skipped' => [], 'adm' => [], 'warnings' => []];
    if (!preg_match($re, $from) || !preg_match($re, $to)) return $bad('Choose the months.');
    if ($from > $to) [$from, $to] = [$to, $from];
    $now = date('Y-m');
    if ($to > $now) return $bad('Only past months and the current month can be marked away.');
    $doaYm = date('Y-m', strtotime($st['doa']));
    if ($from < $doaYm) return $bad('The student was admitted in ' . date('M Y', strtotime($doaYm . '-01')) . '; months before that are already not charged.');
    if ($from < substr(FL_SCORE_FROM, 0, 7)) return $bad('Fee data starts in ' . date('M Y', strtotime(FL_SCORE_FROM)) . '.');
    if (fl_month_diff($from, $to) > 23) return $bad('Mark at most 24 months at a time.');
    $range = fl_month_range($from, $to);
    $d = fl_load($con, [$st['student_id']]);
    $already = $d['away'][$st['student_id']] ?? [];
    $months = array_values(array_filter($range, fn($m) => !isset($already[$m])));
    $skipped = array_values(array_filter($range, fn($m) => isset($already[$m])));
    if (!$months) return $bad('These months are already marked away.');
    $adm = fa_admission_months($d, $st, $months);
    if ($admTo !== null) {
        if (!$adm) $admTo = null;
        elseif (!preg_match($re, $admTo)) return $bad('Choose the month the admission fee moves to.');
        elseif ($admTo <= $to) return $bad('The admission fee can only move to a month after the away months.');
        elseif (isset($already[$admTo])) return $bad(date('M Y', strtotime($admTo . '-01')) . ' is marked away too; choose the first month back.');
        elseif (fl_month_diff($to, $admTo) > 12) return $bad('The admission fee can move at most 12 months ahead.');
    }
    $sid = $st['student_id'];
    $warn = []; $parts = []; $monthly = 0.0; $carry = 0.0;
    $add = function ($key, $label, $amt, $ym) use (&$parts) {
        if ($amt <= 0.005) return;
        $parts[$key] ??= ['label' => $label, 'total' => 0.0, 'months' => []];
        $parts[$key]['total'] += $amt;
        $parts[$key]['months'][$ym] = ($parts[$key]['months'][$ym] ?? 0) + $amt;
    };
    foreach ($months as $ym) {
        $date = $ym . '-01';
        $label = date('M Y', strtotime($date));
        $plan = fl_plan($d['hist'][$sid] ?? [], $date);
        if (!$plan) { $warn[] = $label . ' has no fee plan, so nothing changes in that month.'; continue; }
        $fs = fl_fs_amounts($d, $st, $plan, $ym);
        $monthly += $fs[1];
        foreach ($fs[3] as $cat => $a) $add('fs:' . $cat, $cat, $a, $ym);
        foreach ($d['ssf'][$sid] ?? [] as $x) {
            if (!($x['ef'] <= $date && $date <= $x['eu'])) continue;
            if (stripos((string)$x['remarks'], 'carry') !== false) { $carry += (float)$x['amount']; continue; }
            $add('ssf:' . $x['category_name'], $x['category_name'] . ' (student-specific)', (float)$x['amount'], $ym);
        }
        $mo = fl_month($d, $st, $ym);
        if ($mo['core_paid'] > 0.5) $warn[] = '₹' . number_format($mo['core_paid'], 0) . ' was recorded for ' . $label . '. It stays and counts towards earlier dues, or as advance.';
    }
    $cons = fa_month_concessions($con, $sid, $months);
    return ['ok' => true, 'why' => '', 'months' => $months, 'skipped' => $skipped, 'adm' => $adm, 'adm_to' => $admTo, 'warnings' => $warn,
            'from' => $from, 'to' => $to, 'parts' => $parts, 'monthly' => $monthly, 'carry' => $carry, 'concessions' => $cons];
}

/**
 * Insert the marks (caller runs the transaction). $admTo goes on the admission month(s) in $admMonths.
 * $keep: fees kept due ("fs:<fee>", "ssf:<fee>"); everything else of the month is waived.
 * Concession entries for one of these months only are set to ₹0 (kept with a note, undo puts them back), except those
 * of the admission fee or of a fee kept due.
 */
function fa_insert($con, string $sid, array $months, array $admMonths, ?string $admTo, string $reason, string $by, array $keep = []): array
{
    $keepCol = fl_has_away_keep($con);
    $cons = fa_month_concessions($con, $sid, $months);
    $zeroed = [];
    foreach ($months as $ym) {
        $mine = array_values(array_filter($cons, fn($c) => $c['ym'] === $ym && !fa_con_kept($c, $keep)));
        $undo = $mine ? fa_away_apply_plan($con, ['delete' => $mine, 'modify' => []], $by) : null;
        foreach ($mine as $c) $zeroed[] = $c;
        $sql = "INSERT INTO student_away_months (student_id, ym, admission_to, reason, source, undo_data, created_by" . ($keepCol ? ', keep_due' : '') . ")
                VALUES ($1, $2, $3, $4, 'manual', $5::jsonb, $6" . ($keepCol ? ', $7::jsonb' : '') . ")";
        $p = [$sid, $ym, ($admTo !== null && isset($admMonths[$ym])) ? $admTo : null, $reason, $undo ? json_encode($undo) : null, $by];
        if ($keepCol) $p[] = json_encode(array_values($keep));
        $ok = @pg_query_params($con, $sql, $p);
        if (!$ok) throw new Exception(pg_last_error($con));
    }
    return $zeroed;
}

/**
 * Remove one mark (kept as history). A mark made by the concession clean-up also puts back the concessions it took away.
 * Caller runs the transaction. Returns a short text of what was done.
 */
function fa_remove($con, int $id, string $by, ?string $sid = null): string
{
    $r = pg_query_params($con, "SELECT * FROM student_away_months WHERE id = $1 AND removed_at IS NULL FOR UPDATE", [$id]);
    $row = $r ? pg_fetch_assoc($r) : null;
    if (!$row || ($sid !== null && $row['student_id'] !== $sid)) throw new Exception('that mark was not found (already removed?)');
    $ok = @pg_query_params($con, "UPDATE student_away_months SET removed_at = NOW(), removed_by = $2 WHERE id = $1", [$id, $by]);
    if (!$ok) throw new Exception(pg_last_error($con));
    $done = date('M Y', strtotime($row['ym'] . '-01')) . ' is no longer away';
    if (!empty($row['undo_data'])) {
        $u = json_decode($row['undo_data'], true) ?: [];
        $hasHist = ($h = pg_query($con, "SELECT to_regclass('concession_history') IS NOT NULL")) && pg_fetch_result($h, 0, 0) === 't';
        $n = 0;
        foreach ($u['deleted'] ?? [] as $c) {
            $cols = ['student_id', 'category_id', 'concession_amount', 'reason', 'effective_from', 'effective_until', 'created_by', 'concession_category'];
            $vals = array_map(fn($k) => $c[$k] ?? null, $cols);
            $ok = @pg_query_params($con, "INSERT INTO student_concessions (" . implode(', ', $cols) . ") VALUES ($1, $2, $3, $4, $5, $6, $7, $8) RETURNING id", $vals);
            if (!$ok) throw new Exception(pg_last_error($con));
            $newId = (int)pg_fetch_result($ok, 0, 0);
            if ($hasHist) {
                $ok = @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                    [$newId, $by, json_encode(['note' => 'removed when marked away', 'old_id' => $c['id'] ?? null]), json_encode($c + ['note' => 'put back: away mark removed'])]);
                if (!$ok) throw new Exception(pg_last_error($con));
            }
            $n++;
        }
        foreach ($u['modified'] ?? [] as $m) {
            $cur = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1 FOR UPDATE", [(int)$m['id']]));
            if (!$cur) continue;
            $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = $1, category_id = CASE WHEN $4 THEN $3::int ELSE category_id END,
                                                 reason = CASE WHEN $6 THEN $5 ELSE reason END, updated_at = NOW() WHERE id = $2",
                [$m['old_amount'], (int)$m['id'], $m['old_category_id'] ?? null, array_key_exists('old_category_id', $m) ? 't' : 'f',
                 $m['old_reason'] ?? null, array_key_exists('old_reason', $m) ? 't' : 'f']);
            if (!$ok) throw new Exception(pg_last_error($con));
            if ($hasHist) {
                $new = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1", [(int)$m['id']]));
                @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                    [(int)$m['id'], $by, json_encode($cur), json_encode($new)]);
            }
            $n++;
        }
        if ($n) $done .= '; ' . $n . ' concession entr' . ($n === 1 ? 'y' : 'ies') . ' put back';
    }
    return $done;
}

// ---------------------------------------------------------------- Old data: months waived in full → away (concession_cleanup.php)

/** id of the Admission Fee category (NULL if missing). */
function fa_admission_cat($con): ?int
{
    static $id = false;
    if ($id === false) {
        $r = pg_query($con, "SELECT id FROM fee_categories WHERE category_name = 'Admission Fee' ORDER BY id LIMIT 1");
        $id = $r && pg_num_rows($r) ? (int)pg_fetch_result($r, 0, 0) : null;
    }
    return $id;
}

/**
 * Is this month's monthly fee waived in full by concessions (the usual way an away month was recorded)?
 * $mo: fl_month() of a month that is not away. Returns [own, total] or NULL.
 * own = what the month charges besides the admission fee (monthly + other fees, old dues left out).
 */
function fa_waived(array $mo): ?array
{
    if (!$mo['plan'] || $mo['away']) return null;
    $own = $mo['monthly'] + $mo['misc'] + $mo['ssf'] - $mo['ssf_carry'];
    if ($own <= 0.5) return null;
    $tot = $mo['concession'];
    $adm = 0.0;                                                 // an admission-fee concession waives the admission fee, not the month
    foreach ($mo['concession_items'] ?? [] as $c) if (($c['fee_cat'] ?? '') === 'Admission Fee') $adm += (float)$c['amount'];
    if ($tot - min($adm, $mo['admission']) + 0.5 < $own) return null;   // monthly fee not waived in full
    if ($tot > $own + $mo['admission'] + 0.5) return null;      // bigger than the fee: a write-off of old dues (the check above handles it)
    return [$own, $tot];
}

/**
 * What turning one waived month into an away month does to its concession entries, keeping the student's dues the same.
 * $entries: cc_entries() rows of the student (id, category_id, amount, cat, ef, eu, reason).
 * Entries for this month only are set to ₹0 (kept, with a note); if the concessions also covered the admission fee, that part stays as an
 * admission-fee concession. Repeating entries (e.g. a monthly sibling concession) are left as they are – an away month
 * simply does not use them. Returns ['ok', 'why', 'delete' => [entries set to ₹0], 'modify' => [[entry, new amount, new category]],
 * 'adm_waived' => bool].
 */
function fa_away_plan(array $mo, array $entries, ?int $admCat): array
{
    $w = fa_waived($mo);
    if (!$w) return ['ok' => false, 'why' => 'Not waived in full.'];
    [$own, $tot] = $w;
    $first = $mo['ym'] . '-01';
    $last = date('Y-m-t', strtotime($first));
    $cover = array_values(array_filter($entries, fn($e) => $e['ef'] <= $first && $first <= $e['eu'] && (float)$e['amount'] > 0.009));
    $only = array_values(array_filter($cover, fn($e) => $e['ef'] >= $first && $e['eu'] <= $last));
    if (!$only) return ['ok' => false, 'skip' => true, 'why' => 'Only repeating concessions cover this month (a full scholarship?), so it is left as it is.'];
    // the part that covered the admission fee must stay, as an admission-fee concession
    $keep = round($tot - $own, 2);
    $isAdm = fn($e) => $admCat !== null && (int)$e['category_id'] === $admCat;
    foreach ($cover as $e) if ($isAdm($e)) $keep -= (float)$e['amount'];
    $others = array_values(array_filter($only, fn($e) => !$isAdm($e)));
    usort($others, fn($a, $b) => [(float)$b['amount'], $a['id']] <=> [(float)$a['amount'], $b['id']]);
    $del = []; $mod = [];
    foreach ($others as $e) {
        $a = (float)$e['amount'];
        if ($keep > 0.5) {
            if ($admCat === null) return ['ok' => false, 'why' => 'The concessions also cover the admission fee, but there is no Admission Fee category.'];
            $use = round(min($a, $keep), 2);
            $mod[] = [$e, $use, $admCat];
            $keep -= $use;
        } else {
            $del[] = $e;
        }
    }
    if ($keep > 0.5) return ['ok' => false, 'why' => 'Part of the admission-fee waiver comes from a repeating concession. Please fix it by hand.'];
    return ['ok' => true, 'why' => '', 'delete' => $del, 'modify' => $mod, 'adm_waived' => $tot - $own > 0.5, 'own' => $own, 'total' => $tot];
}

/** Apply a plan (caller runs the transaction). Returns the undo data to keep on the away mark. */
function fa_away_apply_plan($con, array $plan, string $by): array
{
    $hasHist = ($h = pg_query($con, "SELECT to_regclass('concession_history') IS NOT NULL")) && pg_fetch_result($h, 0, 0) === 't';
    $undo = ['deleted' => [], 'modified' => []];
    // entries are not deleted (their history stays linked): they are set to ₹0 with a note, and undo puts the amount back
    $note = ' [month marked away on ' . date('d M Y') . ']';
    foreach ($plan['delete'] as $e) {
        $row = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1 FOR UPDATE", [(int)$e['id']]));
        if (!$row) throw new Exception('concession #' . (int)$e['id'] . ' is missing');
        $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = 0, reason = COALESCE(reason, '') || $2, updated_at = NOW() WHERE id = $1", [(int)$e['id'], $note]);
        if (!$ok) throw new Exception(pg_last_error($con));
        if ($hasHist) {
            $new = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1", [(int)$e['id']]));
            $ok = @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                [(int)$e['id'], $by, json_encode($row), json_encode($new)]);
            if (!$ok) throw new Exception(pg_last_error($con));
        }
        $undo['modified'][] = ['id' => (int)$e['id'], 'old_amount' => $row['concession_amount'], 'old_reason' => $row['reason']];
    }
    foreach ($plan['modify'] as [$e, $amt, $cat]) {
        $row = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1 FOR UPDATE", [(int)$e['id']]));
        if (!$row) throw new Exception('concession #' . (int)$e['id'] . ' is missing');
        $ok = @pg_query_params($con, "UPDATE student_concessions SET concession_amount = $1, category_id = $2, updated_at = NOW() WHERE id = $3", [$amt, $cat, (int)$e['id']]);
        if (!$ok) throw new Exception(pg_last_error($con));
        if ($hasHist) {
            $new = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_concessions WHERE id = $1", [(int)$e['id']]));
            $ok = @pg_query_params($con, "INSERT INTO concession_history (concession_id, changed_by, action, old_values, new_values) VALUES ($1, $2, 'modified', $3::jsonb, $4::jsonb)",
                [(int)$e['id'], $by, json_encode($row), json_encode($new)]);
            if (!$ok) throw new Exception(pg_last_error($con));
        }
        $undo['modified'][] = ['id' => (int)$e['id'], 'old_amount' => $row['concession_amount'], 'old_category_id' => $row['category_id'], 'old_reason' => $row['reason']];
    }
    return $undo;
}
