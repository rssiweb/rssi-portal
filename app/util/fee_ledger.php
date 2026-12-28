<?php
/**
 * Fee ledger – shared calculation for the fee collection page and its export.
 *
 * What a student owes for a month:
 *   fee   = fee structure (Admission Fee only in April or the admission month, Monthly Fee,
 *           any other structured fee) + student-specific fees − concessions
 *   paid  = payments recorded against that month under Admission Fee / Monthly Fee
 *   carry = unpaid balance of the earlier months (see FL_* settings below)
 *   due   = fee − paid + carry
 *
 * Carry-forward rule
 *   • Months before FL_AUTO_CARRY_FROM: the balance runs from April of the same academic
 *     year (old behaviour – March dues used to be added by hand as a student-specific
 *     "Carry forward from March" entry in April).
 *   • From FL_AUTO_CARRY_FROM onward the balance runs, without a break, from FL_LEDGER_START.
 *     So March 2027's unpaid balance appears in April 2027 automatically. The hand-made
 *     April 2026 entries (for March 2026) are inside that ledger and are counted once.
 *     Do NOT add manual "carry forward" entries from April 2027 onward – the page flags them.
 *
 * Fee consistency score (0–100), over the last 6 months up to the selected month (FL_SCORE_MONTHS; the page can switch to 12):
 *   Payments are applied to the oldest unpaid month first; anything paid ahead goes on to the following months. Each month is then:
 *   On time  – fully paid by that month's on-time day (fee_ontime_days, else FL_ONTIME_DAY) ... 100
 *   Late     – fully paid later in the same month ....................................  70
 *   Cleared  – fully paid in a later month ...........................................  40
 *   Partial  – only part paid so far ............................. up to 30 (in proportion)
 *   Unpaid   – nothing paid .........................................................   0
 *   A month that is still running and not yet paid is not counted.
 *   Hand-made carry-forward entries are left out of the score (they are older dues).
 *
 * Away months (student_away_months, migrations/student_away_months.sql)
 *   A month marked away (the child was not coming: left without notice and came back later, or joined the session late)
 *   has no Monthly Fee and no other structured fee, its concessions only count up to what is left of its fee, and it is
 *   never counted in the score (fees kept due in it still carry forward). Old dues keep carrying forward. The admission fee stays in April / the admission month
 *   unless it was moved to the first month back (admission_to); then it is charged in that month instead.
 */

const FL_LEDGER_START    = '2026-04-01';
const FL_AUTO_CARRY_FROM = '2027-04-01';
const FL_SCORE_FROM      = '2025-04-01';   // fee data starts here
const FL_SCORE_MONTHS    = 6;     // the payment habit looks at the last 6 months by default
const FL_HABIT_WINDOWS   = [6, 12];   // 6 = the last 6 months; 12 = the academic year so far (April to the month shown), like Collection health
const FL_ONTIME_DAY      = 10;    // default on-time day; Admin can set another day per month (fee_ontime_days)
const FL_CORE            = ['Admission Fee', 'Monthly Fee'];
const FL_REWARD_SCORE    = 85;    // year score needed (with a full year of study) to be eligible for the yearly reward

function fl_pg_array(array $vals): string
{
    $out = [];
    foreach ($vals as $v) {
        $out[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"';
    }
    return '{' . implode(',', $out) . '}';
}

/** On-time day per month set by Admin (migrations/fee_ontime_days.sql): ['YYYY-MM' => day]. Missing month = FL_ONTIME_DAY. */
function fl_ontime_map($con): array
{
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $r = @pg_query($con, "SELECT to_regclass('fee_ontime_days') IS NOT NULL");
    if (!$r || pg_fetch_result($r, 0, 0) !== 't') return $map;
    $r = pg_query($con, "SELECT ym, day FROM fee_ontime_days");
    while ($r && ($x = pg_fetch_assoc($r))) $map[$x['ym']] = (int)$x['day'];
    return $map;
}
function fl_ontime_day(array $d, string $ym): int
{
    $day = (int)($d['ontime'][$ym] ?? FL_ONTIME_DAY);
    return max(1, min(28, $day));
}
function fl_ordinal(int $n): string
{
    $s = ($n % 100 >= 11 && $n % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    return $n . $s;
}

/** Month key helpers – months are handled as 'YYYY-MM'. */
function fl_add_months(string $ym, int $n): string
{
    [$y, $m] = array_map('intval', explode('-', $ym));
    $t = $y * 12 + ($m - 1) + $n;
    return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1);
}
function fl_month_diff(string $from, string $to): int
{
    [$a, $b] = array_map('intval', explode('-', $from));
    [$c, $d] = array_map('intval', explode('-', $to));
    return ($c * 12 + $d) - ($a * 12 + $b);
}
function fl_month_range(string $from, string $to): array
{
    $out = [];
    for ($k = $from; $k <= $to; $k = fl_add_months($k, 1)) $out[] = $k;
    return $out;
}

/** First month whose balance is carried into $ym (inclusive), as 'YYYY-MM'. */
function fl_carry_start(string $ym): string
{
    if ($ym . '-01' >= FL_AUTO_CARRY_FROM) return substr(FL_LEDGER_START, 0, 7);
    [$y, $m] = array_map('intval', explode('-', $ym));
    return sprintf('%04d-04', $m >= 4 ? $y : $y - 1);
}

/**
 * Students matching the page filters (same rules as before, parameterised).
 * $f: status, year, month (01-12), category[], class[], student_ids[], location
 */
function fl_fetch_students($con, array $f): array
{
    $first = "{$f['year']}-{$f['month']}-01";
    $last  = date('Y-m-t', strtotime($first));
    $sql = "SELECT s.student_id, s.studentname, s.category, s.class, s.doa,
                   s.type_of_admission, s.filterstatus, s.effectivefrom, s.contact
            FROM rssimyprofile_student s
            WHERE s.filterstatus = $1
              AND s.doa <= $2
              AND (s.filterstatus = 'Active' OR (s.filterstatus = 'Inactive' AND s.effectivefrom > $3))";
    $p = [$f['status'], $last, $first];
    if (!empty($f['category']))    { $p[] = fl_pg_array($f['category']);    $sql .= ' AND s.category = ANY($' . count($p) . '::text[])'; }
    if (!empty($f['class']))       { $p[] = fl_pg_array($f['class']);       $sql .= ' AND s.class = ANY($' . count($p) . '::text[])'; }
    if (!empty($f['student_ids'])) { $p[] = fl_pg_array($f['student_ids']); $sql .= ' AND s.student_id = ANY($' . count($p) . '::text[])'; }
    if (($f['location'] ?? '') !== '') { $p[] = (string)$f['location'];     $sql .= ' AND s.preferredbranch::text = $' . count($p); }
    $sql .= ' ORDER BY s.class, s.studentname';
    $r = pg_query_params($con, $sql, $p);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/** Load everything needed for these students in a handful of queries. */
function fl_load($con, array $ids): array
{
    $arr = fl_pg_array($ids);
    $rows = function ($sql, $p = []) use ($con) {
        $r = pg_query_params($con, $sql, $p);
        return $r ? (pg_fetch_all($r) ?: []) : [];
    };
    $d = ['hist' => [], 'ssf' => [], 'con' => [], 'pay' => [], 'fs' => [], 'loc' => [], 'away' => [], 'adm_in' => [], 'ontime' => fl_ontime_map($con)];
    if (fl_has_away($con)) {
        $keepCol = fl_has_away_keep($con) ? "keep_due::text" : "NULL::text";
        foreach ($rows("SELECT student_id, ym, admission_to, COALESCE(reason, '') AS reason, $keepCol AS keep FROM student_away_months
                        WHERE removed_at IS NULL AND student_id = ANY($1::text[])", [$arr]) as $r) {
            // keep: fees kept due in the away month ("fs:<fee>" structured, "ssf:<fee>" student-specific); NULL = marked before
            // this choice existed (then other structured fees were waived and student-specific fees stayed)
            $r['keep'] = $r['keep'] === null ? null : (json_decode($r['keep'], true) ?: []);
            $d['away'][$r['student_id']][$r['ym']] = $r;
            if ($r['admission_to']) $d['adm_in'][$r['student_id']][$r['admission_to']][] = $r['ym'];   // admission fee moved into that month
        }
    }
    foreach ($rows("SELECT student_id, category_type, class, location_id, effective_from::text ef, effective_until::text eu, created_at::text ca
                    FROM student_category_history WHERE is_valid = true AND student_id = ANY($1::text[])
                    ORDER BY effective_from DESC, created_at DESC", [$arr]) as $r) $d['hist'][$r['student_id']][] = $r;
    foreach ($rows("SELECT s.student_id, s.amount, s.remarks, s.effective_from::text ef, COALESCE(s.effective_until,'9999-12-31')::text eu, fc.category_name
                    FROM student_specific_fees s JOIN fee_categories fc ON fc.id = s.category_id
                    WHERE s.student_id = ANY($1::text[]) ORDER BY s.id", [$arr]) as $r) $d['ssf'][$r['student_id']][] = $r;
    foreach ($rows("SELECT c.student_id, c.concession_amount, COALESCE(c.concession_category, '') AS cat, COALESCE(c.reason, '') AS reason,
                           c.effective_from::date::text ef, COALESCE(c.effective_until,'9999-12-31')::date::text eu, COALESCE(fc.category_name, '') AS fee_cat
                    FROM student_concessions c LEFT JOIN fee_categories fc ON fc.id = c.category_id
                    WHERE c.student_id = ANY($1::text[]) ORDER BY c.effective_from, c.id", [$arr]) as $r) $d['con'][$r['student_id']][] = $r;
    foreach ($rows("SELECT p.student_id, p.month, p.academic_year, p.amount, p.collection_date::date::text cd, fc.category_name,
                           COALESCE(p.payment_type, '') AS mode, COALESCE(p.transaction_id, '') AS txn
                    FROM fee_payments p JOIN fee_categories fc ON fc.id = p.category_id
                    WHERE p.student_id = ANY($1::text[]) ORDER BY p.collection_date, p.id", [$arr]) as $r) $d['pay'][$r['student_id']][] = $r;
    $d['fs'] = $rows("SELECT fs.class, fs.student_type, fs.location_id, fs.amount, fs.effective_from::text ef,
                             COALESCE(fs.effective_until,'9999-12-31')::text eu, fc.category_name
                      FROM fee_structure fs JOIN fee_categories fc ON fs.category_id = fc.id");
    foreach ($rows("SELECT id, name FROM office_locations") as $r) $d['loc'][$r['id']] = $r['name'];
    return $d;
}

/** Is the away-months table there (migrations/student_away_months.sql)? */
function fl_has_away($con): bool
{
    static $has = null;
    if ($has === null) {
        $r = @pg_query($con, "SELECT to_regclass('student_away_months') IS NOT NULL");
        $has = $r && pg_fetch_result($r, 0, 0) === 't';
    }
    return $has;
}

/** Does student_away_months have keep_due (migrations/student_away_months_keep.sql)? */
function fl_has_away_keep($con): bool
{
    static $has = null;
    if ($has === null) {
        $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'student_away_months' AND column_name = 'keep_due'");
        $has = $r && pg_num_rows($r) > 0;
    }
    return $has;
}

/** Structured fees of a plan for one month: [admission, monthly, other]. Admission only in April or the admission month. */
function fl_fs_amounts(array $d, array $st, ?array $plan, string $ym): array
{
    $out = [0.0, 0.0, 0.0, []];   // admission, monthly, other, other by fee name
    if (!$plan) return $out;
    $date = $ym . '-01';
    [$y, $m] = array_map('intval', explode('-', $ym));
    $doaY = (int)date('Y', strtotime($st['doa'])); $doaM = (int)date('n', strtotime($st['doa']));
    foreach ($d['fs'] as $f) {
        if ($f['class'] !== $plan['class'] || $f['student_type'] !== $plan['category_type']) continue;
        if ($plan['location_id'] === null ? $f['location_id'] !== null : (string)$f['location_id'] !== (string)$plan['location_id']) continue;
        if (!($f['ef'] <= $date && $date <= $f['eu'])) continue;
        $a = (float)$f['amount'];
        if ($f['category_name'] === 'Admission Fee') {
            if ($m === 4 || ($m === $doaM && $y === $doaY)) $out[0] += $a;
        } elseif ($f['category_name'] === 'Monthly Fee') {
            $out[1] += $a;
        } else {
            $out[2] += $a;
            $out[3][$f['category_name']] = ($out[3][$f['category_name']] ?? 0) + $a;
        }
    }
    return $out;
}

/** Plan (type, class, location) on a date – same rule as the old getStudentInfoForDate(). */
function fl_plan(array $hist, string $date): ?array
{
    $ym = substr($date, 0, 7);
    foreach ($hist as $h) {   // already ordered effective_from DESC, created_at DESC
        $inRange = $h['ef'] <= $date && ($h['eu'] === null || $h['eu'] >= $date);
        if ($inRange || substr((string)$h['ef'], 0, 7) === $ym) {
            if ($h['category_type'] === null || $h['class'] === null) return null;
            return $h;
        }
    }
    return null;
}

/** One month for one student. */
function fl_month(array $d, array $st, string $ym): array
{
    $sid  = $st['student_id'];
    $date = $ym . '-01';
    [$y, $m] = array_map('intval', explode('-', $ym));
    $plan = fl_plan($d['hist'][$sid] ?? [], $date);
    $res = ['ym' => $ym, 'plan' => $plan, 'admission' => 0.0, 'monthly' => 0.0, 'misc' => 0.0, 'away' => false, 'away_reason' => '',
            'away_waived' => [], 'away_kept' => [],
            'admission_moved_to' => null, 'admission_moved_from' => [], 'concession_capped' => 0.0,
            'ssf' => 0.0, 'ssf_carry' => 0.0, 'ssf_items' => [], 'concession' => 0.0, 'concession_nb' => 0.0, 'concession_items' => [],
            'core_paid' => 0.0, 'all_paid' => 0.0, 'pay_items' => []];
    if ($plan) {
        [$res['admission'], $res['monthly'], $res['misc'], $miscItems] = fl_fs_amounts($d, $st, $plan, $ym);
        // away month: no monthly fee; other fees are waived unless kept due; the admission fee stays unless it was moved
        $aw = $d['away'][$sid][$ym] ?? null;
        $keep = null;
        if ($aw) {
            $res['away'] = true; $res['away_reason'] = $aw['reason'];
            $keep = $aw['keep'];
            if ($res['monthly'] > 0) $res['away_waived']['Monthly Fee'] = $res['monthly'];
            $res['monthly'] = 0.0; $res['misc'] = 0.0;
            foreach ($miscItems as $cat => $a) {
                if ($keep !== null && in_array('fs:' . $cat, $keep, true)) { $res['misc'] += $a; $res['away_kept'][$cat] = $a; }
                else $res['away_waived'][$cat] = $a;
            }
            if ($aw['admission_to'] && $res['admission'] > 0) { $res['admission_moved_to'] = $aw['admission_to']; $res['admission'] = 0.0; }
        }
        // admission fee moved into this month from an away month
        foreach ($d['adm_in'][$sid][$ym] ?? [] as $src) {
            $srcPlan = fl_plan($d['hist'][$sid] ?? [], $src . '-01');
            $a = fl_fs_amounts($d, $st, $srcPlan, $src)[0];
            if ($a > 0) { $res['admission'] += $a; $res['admission_moved_from'][] = $src; }
        }
        foreach ($d['ssf'][$sid] ?? [] as $s) {
            if (!($s['ef'] <= $date && $date <= $s['eu'])) continue;
            if ($res['away'] && $keep !== null && stripos((string)$s['remarks'], 'carry') === false) {   // old dues are never waived
                if (!in_array('ssf:' . $s['category_name'], $keep, true)) { $res['away_waived'][$s['category_name'] . ' (student)'] = ($res['away_waived'][$s['category_name'] . ' (student)'] ?? 0) + (float)$s['amount']; continue; }
                $res['away_kept'][$s['category_name'] . ' (student)'] = ($res['away_kept'][$s['category_name'] . ' (student)'] ?? 0) + (float)$s['amount'];
            }
            $res['ssf'] += (float)$s['amount'];
            if (stripos((string)$s['remarks'], 'carry') !== false) $res['ssf_carry'] += (float)$s['amount'];
            $res['ssf_items'][] = ['category' => $s['category_name'], 'amount' => $s['amount'], 'remarks' => $s['remarks'],
                                   'from' => $s['ef']];
        }
        foreach ($d['con'][$sid] ?? [] as $c) {
            if (!($c['ef'] <= $date && $date <= $c['eu'])) continue;
            // away month: only an admission-fee concession still has something to discount; the others are not used
            if ($res['away'] && ($c['fee_cat'] ?? '') !== 'Admission Fee'
                && !($keep && (in_array('fs:' . ($c['fee_cat'] ?? ''), $keep, true) || in_array('ssf:' . ($c['fee_cat'] ?? ''), $keep, true)))) {
                $res['concession_capped'] += (float)$c['concession_amount']; continue;
            }
            $res['concession'] += (float)$c['concession_amount'];
            if ($c['cat'] === 'non_billable') $res['concession_nb'] += (float)$c['concession_amount'];
            $res['concession_items'][] = ['cat' => $c['cat'], 'amount' => (float)$c['concession_amount'], 'reason' => $c['reason'], 'fee_cat' => $c['fee_cat'] ?? '',
                                          'from' => $c['ef'], 'until' => $c['eu'] === '9999-12-31' ? '' : $c['eu']];
        }
    }
    $name = date('F', mktime(0, 0, 0, $m, 1, $y));
    foreach ($d['pay'][$sid] ?? [] as $p) {
        if ($p['month'] !== $name || (string)$p['academic_year'] !== (string)$y) continue;
        $res['all_paid'] += (float)$p['amount'];
        $core = in_array($p['category_name'], FL_CORE, true);
        if ($core) $res['core_paid'] += (float)$p['amount'];
        $res['pay_items'][] = ['category' => $p['category_name'], 'amount' => (float)$p['amount'], 'date' => $p['cd'], 'mode' => $p['mode'], 'core' => $core];
    }
    $res['base'] = $res['admission'] + $res['monthly'] + $res['misc'];
    if ($res['away']) {
        // concessions only up to the fees left in the month (they never turn into a waiver of old dues)
        $room = max(0.0, $res['admission'] + $res['misc'] + $res['ssf'] - $res['ssf_carry']);
        if ($res['concession'] > $room) {
            $res['concession_capped'] += $res['concession'] - $room;
            $res['concession_nb'] = min($res['concession_nb'], $room);
            $res['concession'] = $room;
        }
    }
    $res['fee']  = $res['base'] + $res['ssf'] - $res['concession'];
    return $res;
}

/** Order of what a payment pays off: by month, and inside a month the older dues ("<ym>#…") before the month's own fee. */
function fl_bal_order(array $bal): array
{
    uksort($bal, fn($a, $b) => [substr($a, 0, 7), strlen($a) > 7 ? 0 : 1, $a] <=> [substr($b, 0, 7), strlen($b) > 7 ? 0 : 1, $b]);
    return $bal;
}

/**
 * Score for one student. $months: ym => fl_month() result, covering the score window.
 * Payments are applied to the oldest unpaid month first (by collection date), so a month
 * paid off later still gets some credit, and the month it was paid in is judged on its own.
 */
function fl_score(array $d, array $st, array $months, string $selYm, string $today, ?string $fromYm = null, ?string $asOf = null): array
{
    // $asOf: judge as it stood on that date (payments collected later are ignored); used for the health trend
    $sid = $st['student_id'];
    $doaYm = date('Y-m', strtotime($st['doa']));
    $start = max($fromYm ?? fl_add_months($selYm, -(FL_SCORE_MONTHS - 1)), substr(FL_SCORE_FROM, 0, 7), $doaYm);
    $window = $start <= $selYm ? fl_month_range($start, $selYm) : [];
    $inWindow = array_flip($window);
    // months to judge, with the amount owed for each (hand-made carry entries left out)
    // A month whose concession is bigger than its fee is a waiver of earlier dues (that is how arrears are written off):
    // the extra amount is taken off the oldest unpaid months, as a lower fee – not as a payment.
    $bal = []; $fees = []; $cleared = []; $applied = []; $lastPay = [];
    $events = [];
    // Money owed that is NOT judged is still paid off first (oldest first), so a payment that clears it is never
    // mistaken for an advance on later months:
    //   - dues from before the window (the running balance the window starts with),
    //   - hand-made carry-forward entries (older dues), counted once in the month they start,
    //   - fees kept due in away months.
    // These are keyed "<ym>#…" so they sort just before that month's own fee and are left out of the months judged.
    $prevYm = $window ? fl_add_months($window[0], -1) : null;
    $carryFrom = $window ? max(fl_carry_start($window[0]), substr(FL_SCORE_FROM, 0, 7), $doaYm) : null;
    if ($window && $carryFrom <= $prevYm) {
        $open = 0.0;
        foreach (fl_month_range($carryFrom, $prevYm) as $ym) {
            $mo = fl_month($d, $st, $ym);
            if ($mo['plan']) $open += $mo['fee'] - $mo['core_paid'];
        }
        if ($open > 0.5) $bal[$window[0] . '#0'] = $open;
    }
    $seenCarry = [];
    foreach ($window as $ym) {
        $mo = $months[$ym] ?? null;
        if (!$mo || !$mo['plan']) continue;
        $old = 0.0;
        foreach ($mo['ssf_items'] as $it) {
            if (stripos((string)$it['remarks'], 'carry') === false) continue;
            $key = $it['category'] . '|' . $it['amount'] . '|' . $it['from'];
            if (isset($seenCarry[$key])) continue;
            $seenCarry[$key] = true;
            $old += (float)$it['amount'];
        }
        if (!empty($mo['away'])) {                      // away months are never judged; what was kept due still has to be paid
            $kept = $mo['fee'] - $mo['ssf_carry'];
            if ($old + max(0.0, $kept) > 0.5) $bal[$ym . '#1'] = $old + max(0.0, $kept);
            continue;
        }
        if ($old > 0.5) $bal[$ym . '#1'] = $old;
        $fee = $mo['fee'] - $mo['ssf_carry'];
        if ($fee < -0.5) { $events[] = [$ym . '-01', $ym, -$fee, 'waive']; continue; }
        if ($fee <= 0) continue;
        $bal[$ym] = $fee; $fees[$ym] = $fee; $applied[$ym] = 0.0;
    }
    $bal = fl_bal_order($bal);
    // core payments inside the window
    foreach ($d['pay'][$sid] ?? [] as $p) {
        if (!in_array($p['category_name'], FL_CORE, true)) continue;
        $t = strtotime('1 ' . $p['month'] . ' ' . $p['academic_year']);
        if (!$t) continue;
        $lab = date('Y-m', $t);
        if ($asOf !== null && (string)$p['cd'] > $asOf) continue;
        if (isset($inWindow[$lab])) $events[] = [(string)$p['cd'], $lab, (float)$p['amount'], 'pay'];
    }
    if ($asOf !== null) $events = array_values(array_filter($events, fn($e) => $e[3] === 'pay' || $e[0] <= $asOf));
    // oldest first; on the same day a waiver goes before a payment
    usort($events, fn($a, $b) => [$a[0], $a[3] === 'pay' ? 1 : 0, $a[1]] <=> [$b[0], $b[3] === 'pay' ? 1 : 0, $b[1]]);
    foreach ($events as [$cd, $lab, $amt, $kind]) {
        foreach ($bal as $ym => $left) {
            if ($amt <= 0.001) break;
            if ($left <= 0.001) continue;
            // a waiver only lowers older months; a payment clears its own and older months first (oldest first), and what
            // is left is an advance that goes on to the following months – counted as paid on the day it was paid
            if ($kind === 'waive' && substr($ym, 0, 7) >= $lab) continue;
            $use = min($left, $amt);
            $bal[$ym] -= $use; $amt -= $use;
            if (!isset($fees[$ym])) continue;               // older dues: paid off, not judged
            if ($kind === 'pay') {
                $applied[$ym] += $use;
                $lastPay[$ym] = $cd;                          // last payment that went to this month
                if ($bal[$ym] <= 1 && !isset($cleared[$ym])) $cleared[$ym] = $cd;   // ₹1 tolerance
            } else {
                $fees[$ym] -= $use;
                if ($fees[$ym] <= 1) {                       // waived in full: nothing was owed, so the month is not judged
                    unset($bal[$ym], $fees[$ym], $applied[$ym], $cleared[$ym]);
                } elseif ($bal[$ym] <= 1 && !isset($cleared[$ym])) {
                    $cleared[$ym] = $cd;                     // the part paid earlier now covers the lower fee
                }
            }
        }
    }
    $hist = [];
    foreach ($fees as $ym => $fee) {
        $cut = sprintf('%s-%02d', $ym, fl_ontime_day($d, $ym));
        $end = date('Y-m-t', strtotime($ym . '-01'));
        $c = $cleared[$ym] ?? null;
        if ($c !== null && $c <= $cut)      $h = ['status' => 'ontime',  'pts' => 100];
        elseif ($c !== null && $c <= $end)  $h = ['status' => 'late',    'pts' => 70];
        elseif ($end >= $today)             $h = ['status' => 'open',    'pts' => null];
        elseif ($c !== null)                $h = ['status' => 'cleared', 'pts' => 40];
        elseif ($applied[$ym] > 0)          $h = ['status' => 'partial', 'pts' => (int)round(30 * min(1, $applied[$ym] / $fee))];
        else                                $h = ['status' => 'unpaid',  'pts' => 0];
        $hist[] = ['ym' => $ym, 'fee' => $fee, 'paid' => $applied[$ym], 'cleared_on' => $c, 'last_paid' => $lastPay[$ym] ?? null] + $h;
    }
    $pts = array_values(array_filter(array_column($hist, 'pts'), fn($v) => $v !== null));
    $score = $pts ? (int)round(array_sum($pts) / count($pts)) : null;
    $trend = 'flat';
    if (count($pts) >= 4) {
        $last = array_slice($pts, -3);
        $prev = array_slice($pts, max(0, count($pts) - 6), min(3, count($pts) - 3));
        $diff = array_sum($last) / count($last) - array_sum($prev) / count($prev);
        $trend = $diff >= 10 ? 'up' : ($diff <= -10 ? 'down' : 'flat');
    }
    $band = $score === null ? 'new' : ($score >= 85 ? 'excellent' : ($score >= 65 ? 'good' : ($score >= 40 ? 'irregular' : 'risk')));
    return ['score' => $score, 'band' => $band, 'trend' => $trend, 'months' => $hist, 'scored' => count($pts)];
}

/**
 * Main entry: rows for the selected month (same fields as the old page, plus score data).
 */
function fl_compute($con, array $students, string $year, string $monthNumber, ?string $today = null, ?int $window = null): array
{
    // $window: months the payment habit looks back (6 or 12); the export and the page pass the same value
    $W = in_array($window, FL_HABIT_WINDOWS, true) ? $window : FL_SCORE_MONTHS;
    // First month the habit looks at for a month $ym: 6 → rolling 6 months; 12 → April of that academic year
    $habitFrom = function (string $ym) use ($W): string {
        if ($W !== 12) return fl_add_months($ym, -($W - 1));
        [$y, $m] = array_map('intval', explode('-', $ym));
        return sprintf('%04d-04', $m >= 4 ? $y : $y - 1);
    };
    if (!$students) return [];
    $today = $today ?? date('Y-m-d');
    $selYm = sprintf('%04d-%02d', (int)$year, (int)$monthNumber);
    $d = fl_load($con, array_column($students, 'student_id'));
    $carryFrom = fl_carry_start($selYm);
    $scoreFrom = max(fl_add_months($selYm, -($W - 1)), substr(FL_SCORE_FROM, 0, 7));
    [$sy, $sm] = array_map('intval', explode('-', $selYm));
    $ayStart = sprintf('%04d-04', $sm >= 4 ? $sy : $sy - 1);           // this academic year
    $prevAyStart = fl_add_months($ayStart, -12);                         // previous academic year
    $prevAyEnd = fl_add_months($selYm, -12);                             // same point last year
    // health trend: each month of this and last academic year, judged as it stood at that month's end
    $trendMonths = [];
    foreach (fl_month_range($prevAyStart, $selYm) as $ym) $trendMonths[] = $ym;
    $from = min($carryFrom, $scoreFrom, fl_add_months($prevAyStart, -($W - 1)));
    $out = [];
    foreach ($students as $st) {
        $months = [];
        foreach (fl_month_range($from, $selYm) as $ym) $months[$ym] = fl_month($d, $st, $ym);
        $cur = $months[$selYm];
        $base = [
            'student_id' => $st['student_id'], 'studentname' => $st['studentname'], 'class' => $st['class'],
            'contact' => $st['contact'], 'doa' => date('d-M-Y', strtotime($st['doa'])), 'doa_raw' => $st['doa'],
            'category' => $st['category'] ?? null,
        ];
        $score = fl_score($d, $st, $months, $selYm, $today, $habitFrom($selYm));
        // Year score: the same monthly points from April of this academic year up to the selected month (final once March is over)
        $yr = fl_score($d, $st, $months, $selYm, $today, $ayStart);
        $doaYmY = date('Y-m', strtotime($st['doa']));
        $fullYear = $doaYmY <= $ayStart;                       // joined by April
        foreach (fl_month_range($ayStart, $selYm) as $ym) {
            $mo = $months[$ym] ?? null;
            if (empty($mo['plan'])) { $fullYear = false; continue; }        // a month without a fee plan
            if (!empty($mo['away'])) { $fullYear = false; continue; }      // marked away
            // a month waived in full as non-billable = the child was away, so not a full year of study
            $own = $mo['base'] + $mo['ssf'] - $mo['ssf_carry'];
            if ($own > 0.5 && $mo['concession_nb'] >= $own - 0.5) $fullYear = false;
        }
        $yearScore = [
            'score' => $yr['score'], 'band' => $yr['band'],
            'counted' => $yr['scored'], 'months' => count($yr['months']),   // months judged, of the months with a fee
            'full_year' => $fullYear,
            'eligible' => $fullYear && $yr['score'] !== null && $yr['score'] >= FL_REWARD_SCORE,
            'final' => fl_add_months($ayStart, 11) <= $selYm && date('Y-m-t', strtotime($selYm . '-01')) < $today,
            'ay' => substr($ayStart, 0, 4) . '-' . substr((string)((int)substr($ayStart, 0, 4) + 1), 2),
        ];
        $scoreHist = [];
        foreach ($trendMonths as $ym) {
            if ($ym < substr(FL_SCORE_FROM, 0, 7)) continue;
            $asOf = min($today, date('Y-m-t', strtotime($ym . '-01')));
            $sh = fl_score($d, $st, $months, $ym, $asOf, $habitFrom($ym), $asOf);
            if ($sh['score'] !== null) $scoreHist[$ym] = $sh['score'];
        }
        // month-by-month status over this and last academic year (for the year chart).
        // The chart counts Admission + Monthly fee only (less concessions); other fees are left out.
        // Same method as the score: Admission/Monthly payments clear the oldest unpaid month first.
        $coreMonths = [];
        foreach ($months as $ym => $m) {
            $coreMonths[$ym] = ['fee' => max(0.0, $m['admission'] + $m['monthly'] - $m['concession']), 'ssf_carry' => 0.0] + $m;
        }
        $yearMonths = [];
        foreach (fl_score($d, $st, $coreMonths, $selYm, $today, $prevAyStart)['months'] as $mo) {
            // paid = the part of this month's fee that has been paid (old dues paid in this month go to the older months), so never above 100%
            $yearMonths[$mo['ym']] = ['status' => $mo['status'], 'fee' => $mo['fee'], 'paid' => min($mo['fee'], $mo['paid'])];
        }
        // Collected (year chart): each month as the fee page showed it for that month – that month's admission + monthly fee
        // (less concession; hand-entered old dues count as arrears), arrears brought in from earlier months, and the
        // Admission/Monthly payments recorded for that month. Same carry rules as the cards.
        $yearColl = [];
        $collFee = function (array $mo) { return $mo['admission'] + $mo['monthly'] + $mo['ssf_carry'] - $mo['concession']; };
        $doaYmC = date('Y-m', strtotime($st['doa']));
        foreach (fl_month_range($prevAyStart, $selYm) as $ym) {
            $mo = $months[$ym] ?? null;
            if (!$mo || !$mo['plan'] || $ym < $doaYmC) continue;
            $cf = fl_carry_start($ym);
            $carryC = 0.0;
            if ($cf < $ym) {
                foreach (fl_month_range($cf, fl_add_months($ym, -1)) as $pm) {
                    if ($pm < $doaYmC || empty($months[$pm]['plan'])) continue;
                    $carryC += $collFee($months[$pm]) - $months[$pm]['core_paid'];
                }
            }
            $yearColl[$ym] = ['fee' => $collFee($mo), 'carry' => $carryC, 'paid' => $mo['core_paid']];
        }
        $manualCarryNew = false;
        foreach ($d['ssf'][$st['student_id']] ?? [] as $s) {
            if (stripos((string)$s['remarks'], 'carry') !== false && $s['ef'] >= FL_AUTO_CARRY_FROM) $manualCarryNew = true;
        }
        if (!$cur['plan']) {
            $out[] = $base + [
                'student_type' => 'Class not tagged / No active plan', 'no_active_plan' => true, 'location_name' => null,
                'admission_fee' => 0, 'monthly_fee' => 0, 'miscellaneous' => 0, 'student_specific_fees' => 0,
                'student_specific_details' => [], 'total_fee' => 0, 'concession_amount' => 0, 'carry_forward' => 0,
                'net_fee' => 0, 'paid_amount' => 0, 'core_paid_amount' => 0, 'due_amount' => 0,
                'score' => $score, 'year_months' => $yearMonths, 'year_coll' => $yearColl, 'manual_carry_flag' => $manualCarryNew, 'score_hist' => $scoreHist, 'year_score' => $yearScore,
                'concession_items' => [], 'concession_non_billable' => 0, 'pay_items' => $cur['pay_items'],
            ];
            continue;
        }
        // carry: earlier months of the ledger, skipping months before admission and months without a plan
        $carry = 0.0;
        $doaYm = date('Y-m', strtotime($st['doa']));
        if ($carryFrom < $selYm) {
            foreach (fl_month_range($carryFrom, fl_add_months($selYm, -1)) as $ym) {
                if ($ym < $doaYm) continue;
                $mo = $months[$ym];
                if (!$mo['plan']) continue;
                $carry += $mo['fee'] - $mo['core_paid'];
            }
        }
        $monthFee = $cur['base'] + $cur['ssf'];          // before concession
        $netFee = $monthFee - $cur['concession'];
        $loc = $cur['plan']['location_id'];
        $out[] = $base + [
            'student_type' => htmlspecialchars($cur['plan']['class']) . '/' . htmlspecialchars($cur['plan']['category_type']),
            'plan_class' => $cur['plan']['class'], 'plan_type' => $cur['plan']['category_type'],
            'location_name' => $loc !== null ? ($d['loc'][$loc] ?? null) : null,
            'admission_fee' => $cur['admission'], 'monthly_fee' => $cur['monthly'], 'miscellaneous' => $cur['misc'],
            'student_specific_fees' => $cur['ssf'], 'student_specific_details' => $cur['ssf_items'],
            'total_fee' => $cur['base'], 'concession_amount' => $cur['concession'], 'carry_forward' => $carry,
            'net_fee' => $monthFee + $carry,                  // same meaning as before (fees + carry, before concession)
            'month_net' => $netFee,                           // this month only, after concession
            'paid_amount' => $cur['all_paid'], 'core_paid_amount' => $cur['core_paid'],
            'due_amount' => ($netFee - $cur['core_paid']) + $carry,
            'score' => $score, 'year_months' => $yearMonths, 'year_coll' => $yearColl, 'manual_carry_flag' => $manualCarryNew, 'score_hist' => $scoreHist, 'year_score' => $yearScore,
            'concession_items' => $cur['concession_items'], 'concession_non_billable' => $cur['concession_nb'], 'pay_items' => $cur['pay_items'],
            'ontime_day' => fl_ontime_day($d, $selYm),
            'away' => $cur['away'], 'away_reason' => $cur['away_reason'], 'admission_moved_to' => $cur['admission_moved_to'],
            'admission_moved_from' => $cur['admission_moved_from'], 'concession_capped' => $cur['concession_capped'], 'away_waived' => $cur['away_waived'], 'away_kept' => $cur['away_kept'],
        ];
    }
    return $out;
}

/**
 * Month cards for one student (payment history): for each month from $fromYm to $toYm, the same fee, concession, carry
 * and due figures fl_compute() gives for that month, without the score work – so one load serves the whole year.
 * $d: fl_load() for this student.
 */
function fl_card_months(array $d, array $st, string $fromYm, string $toYm): array
{
    $cache = [];
    $mo = function (string $ym) use (&$cache, $d, $st) { return $cache[$ym] ??= fl_month($d, $st, $ym); };
    $doaYm = date('Y-m', strtotime($st['doa']));
    $out = [];
    foreach (fl_month_range($fromYm, $toYm) as $ym) {
        $cur = $mo($ym);
        if (!$cur['plan']) {
            $out[$ym] = ['no_active_plan' => true, 'admission_fee' => 0, 'monthly_fee' => 0, 'miscellaneous' => 0, 'student_specific_fees' => 0,
                         'student_specific_details' => [], 'total_fee' => 0, 'concession_amount' => 0, 'carry_forward' => 0, 'month_net' => 0,
                         'due_amount' => 0, 'away' => false];
            continue;
        }
        $carry = 0.0;
        $cf = fl_carry_start($ym);
        if ($cf < $ym) {
            foreach (fl_month_range($cf, fl_add_months($ym, -1)) as $pm) {
                if ($pm < $doaYm) continue;
                $x = $mo($pm);
                if (!$x['plan']) continue;
                $carry += $x['fee'] - $x['core_paid'];
            }
        }
        $netFee = $cur['base'] + $cur['ssf'] - $cur['concession'];
        $out[$ym] = [
            'admission_fee' => $cur['admission'], 'monthly_fee' => $cur['monthly'], 'miscellaneous' => $cur['misc'],
            'student_specific_fees' => $cur['ssf'], 'student_specific_details' => $cur['ssf_items'],
            'total_fee' => $cur['base'], 'concession_amount' => $cur['concession'], 'carry_forward' => $carry,
            'month_net' => $netFee, 'due_amount' => ($netFee - $cur['core_paid']) + $carry,
            'away' => $cur['away'], 'away_reason' => $cur['away_reason'], 'admission_moved_to' => $cur['admission_moved_to'],
            'admission_moved_from' => $cur['admission_moved_from'], 'concession_capped' => $cur['concession_capped'],
            'away_waived' => $cur['away_waived'], 'away_kept' => $cur['away_kept'],
        ];
    }
    return $out;
}

/**
 * Months where a student's concessions would be more than the fee (used when a concession is saved).
 * $extra: concession being added per month. Returns [['ym' => 'YYYY-MM', 'fee' => x, 'concession' => y], ...].
 */
function fl_over_concession($con, string $studentId, string $fromYm, string $toYm, float $extra = 0.0, ?array $d = null): array
{
    $r = pg_query_params($con, "SELECT student_id, doa FROM rssimyprofile_student WHERE student_id = $1", [$studentId]);
    $st = $r ? pg_fetch_assoc($r) : null;
    if (!$st) return [];
    $d = $d ?? fl_load($con, [$studentId]);
    $out = [];
    foreach (fl_month_range($fromYm, $toYm) as $ym) {
        $mo = fl_month($d, $st, $ym);
        if (!$mo['plan']) continue;
        $fee = $mo['base'] + $mo['ssf'] - $mo['ssf_carry'];          // the month's own fee (old dues left out)
        $conc = $mo['concession'] + $extra;
        if ($conc > $fee + 0.5) $out[] = ['ym' => $ym, 'fee' => $fee, 'concession' => $conc];
    }
    return $out;
}

/** Totals and month-by-month trend for the dashboard. */
function fl_summary(array $rows, string $selYm): array
{
    $s = ['total_students' => count($rows), 'total_fee' => 0, 'total_concession' => 0, 'total_net_fee' => 0,
          'total_paid' => 0, 'total_due' => 0, 'total_carry_forward' => 0, 'month_expected' => 0,
          'outstanding' => 0, 'credit' => 0, 'due_count' => 0, 'clear_count' => 0, 'no_plan' => 0,
          'bands' => ['excellent' => 0, 'good' => 0, 'irregular' => 0, 'risk' => 0, 'new' => 0],
          'month_status' => ['ontime' => 0, 'late' => 0, 'cleared' => 0, 'partial' => 0, 'unpaid' => 0, 'open' => 0],
          'trend' => [], 'scores' => [], 'conc_nb' => 0, 'conc_cats' => []];
    foreach ($rows as $r) {
        $s['total_fee'] += $r['total_fee'];
        $s['total_concession'] += $r['concession_amount'];
        $s['conc_nb'] += $r['concession_non_billable'] ?? 0;
        foreach ($r['concession_items'] ?? [] as $ci) {
            if ($ci['cat'] === 'non_billable') continue;
            $k = $ci['cat'] !== '' ? $ci['cat'] : 'other';
            $s['conc_cats'][$k] = ($s['conc_cats'][$k] ?? 0) + $ci['amount'];
        }
        $s['total_net_fee'] += $r['net_fee'];
        $s['total_paid'] += $r['core_paid_amount'];
        $s['total_due'] += $r['due_amount'];
        $s['total_carry_forward'] += $r['carry_forward'];
        $s['month_expected'] += $r['month_net'] ?? 0;
        if (!empty($r['no_active_plan'])) { $s['no_plan']++; }
        elseif ($r['due_amount'] > 0.5) { $s['outstanding'] += $r['due_amount']; $s['due_count']++; }
        else { $s['credit'] += min(0, $r['due_amount']); $s['clear_count']++; }
        $sc = $r['score'];
        $s['bands'][$sc['band']]++;
        if ($sc['score'] !== null) $s['scores'][] = $sc['score'];
        foreach ($sc['months'] as $mo) {
            $s['trend'][$mo['ym']][$mo['status']] = ($s['trend'][$mo['ym']][$mo['status']] ?? 0) + 1;
            if ($mo['ym'] === $selYm) $s['month_status'][$mo['status']]++;
        }
    }
    // Year chart: this academic year vs last, by month (Apr..Mar)
    [$sy, $sm] = array_map('intval', explode('-', $selYm));
    $ayStart = sprintf('%04d-04', $sm >= 4 ? $sy : $sy - 1);
    $agg = [];
    foreach ($rows as $r) {
        foreach ($r['year_months'] ?? [] as $ym => $mo) {
            $a = &$agg[$ym];
            $a['billed'] = ($a['billed'] ?? 0) + 1;
            $a['ontime'] = ($a['ontime'] ?? 0) + ($mo['status'] === 'ontime' ? 1 : 0);
            $a['inmonth'] = ($a['inmonth'] ?? 0) + (in_array($mo['status'], ['ontime', 'late'], true) ? 1 : 0);
            unset($a);
        }
        foreach ($r['year_coll'] ?? [] as $ym => $c) {
            $a = &$agg[$ym];
            $a['fee'] = ($a['fee'] ?? 0) + $c['fee'];
            $a['carry'] = ($a['carry'] ?? 0) + $c['carry'];
            $a['paid'] = ($a['paid'] ?? 0) + $c['paid'];
            unset($a);
        }
    }
    $year = ['labels' => [], 'cur' => [], 'prev' => []];
    for ($i = 0; $i < 12; $i++) {
        $cur = fl_add_months($ayStart, $i);
        $prev = fl_add_months($ayStart, $i - 12);
        $year['labels'][] = date('M', strtotime($cur . '-01'));
        foreach (['cur' => $cur, 'prev' => $prev] as $k => $ym) {
            $a = $agg[$ym] ?? null;
            // Collected = payments recorded for the month ÷ (that month's fee + arrears brought in), as on the "Collected" card
            $due = $a ? ($a['fee'] ?? 0) + max(0, $a['carry'] ?? 0) : 0;
            $year[$k][] = ($a && $ym <= $selYm && (!empty($a['billed']) || $due > 0)) ? [
                'ym' => $ym,
                'ontime' => !empty($a['billed']) ? round(100 * $a['ontime'] / $a['billed']) : null,
                'inmonth' => !empty($a['billed']) ? round(100 * $a['inmonth'] / $a['billed']) : null,
                'collected' => $due > 0 ? round(100 * ($a['paid'] ?? 0) / $due) : null,
                'billed' => $a['billed'] ?? 0, 'ontime_n' => $a['ontime'] ?? 0, 'inmonth_n' => $a['inmonth'] ?? 0,
                'fee' => round($a['fee'] ?? 0), 'arrears' => round(max(0, $a['carry'] ?? 0)), 'due' => round($due), 'paid' => round($a['paid'] ?? 0),
            ] : null;
        }
    }
    $y0 = (int)substr($ayStart, 0, 4);
    $year['cur_label'] = $y0 . '-' . substr((string)($y0 + 1), 2);
    $year['prev_label'] = ($y0 - 1) . '-' . substr((string)$y0, 2);
    $s['year'] = $year;
    // Collection health by month (average student score at each month's end): this academic year vs last
    $hs = [];
    foreach ($rows as $r) foreach ($r['score_hist'] ?? [] as $ym => $sc) $hs[$ym][] = $sc;
    $health = ['cur' => [], 'prev' => [], 'cur_n' => [], 'prev_n' => []];
    for ($i = 0; $i < 12; $i++) {
        foreach (['cur' => fl_add_months($ayStart, $i), 'prev' => fl_add_months($ayStart, $i - 12)] as $k => $ym) {
            $v = ($ym <= $selYm && !empty($hs[$ym])) ? $hs[$ym] : null;
            $health[$k][] = $v ? (int)round(array_sum($v) / count($v)) : null;
            $health[$k . '_n'][] = $v ? count($v) : 0;
        }
    }
    $s['health'] = $health;
    arsort($s['conc_cats']);
    ksort($s['trend']);
    $s['trend'] = array_slice($s['trend'], -6, null, true);
    $s['avg_score'] = $s['scores'] ? (int)round(array_sum($s['scores']) / count($s['scores'])) : null;
    return $s;
}
