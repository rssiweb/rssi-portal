<?php
/*
 * Monthly ration eligibility (rssi-member/ration_eligibility.php). Needs migrations/ration_eligibility.sql.
 *
 * Each student category is linked to a rule set (several categories can share one) or marked not eligible.
 * For a check you choose the ration month, the attendance date range and the month fees must be cleared up to.
 * Every active student is then checked in this order:
 *   1. attendance %   – same rule as the report card / attendance summary (rc_attendance in util/report_card.php)
 *   2. payment plan   – the student's plan (Basic, Premium, …) in the ration month must be one the rule set allows
 *   3. fees           – nothing due up to the "fees cleared up to" month (same calculation as Fee collection, util/fee_ledger.php)
 *   4. ID card        – no ID card order whose payment is still pending (Paid / Fee Waived are fine); can be waived per student
 * Students who pass every check that applies are eligible.
 */
require_once __DIR__ . '/report_card.php';
require_once __DIR__ . '/fee_ledger.php';

const RA_ID_PAID = ['paid', 'fee waived'];

function ra_q($con, string $sql, array $p = []): array
{
    $r = @pg_query_params($con, $sql, $p);
    if (!$r) { error_log('[ration] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
}

function ra_ready($con): bool
{
    $r = @pg_query($con, "SELECT to_regclass('public.ration_rule_sets') IS NOT NULL AND to_regclass('public.ration_category_rules') IS NOT NULL AND to_regclass('public.ration_runs') IS NOT NULL");
    return $r && pg_fetch_result($r, 0, 0) === 't';
}

function ra_rule_sets($con): array
{
    $out = [];
    foreach (ra_q($con, "SELECT id, name, min_attendance, array_to_json(plans) AS plans, require_fees, require_id_card FROM ration_rule_sets ORDER BY name") as $x) {
        $x['plans'] = json_decode($x['plans'] ?: '[]', true) ?: [];
        $x['require_fees'] = $x['require_fees'] === 't';
        $x['require_id_card'] = $x['require_id_card'] === 't';
        $x['min_attendance'] = (float)$x['min_attendance'];
        $out[(int)$x['id']] = $x;
    }
    return $out;
}

/** category => rule set id (null = not eligible); categories with no row are "not set". */
function ra_category_rules($con): array
{
    $out = [];
    foreach (ra_q($con, "SELECT category, rule_set_id FROM ration_category_rules") as $x) $out[$x['category']] = $x['rule_set_id'] !== null ? (int)$x['rule_set_id'] : null;
    return $out;
}

function ra_categories($con): array
{
    return array_column(ra_q($con, "SELECT DISTINCT category FROM rssimyprofile_student WHERE filterstatus = 'Active' AND category IS NOT NULL AND category <> '' ORDER BY 1"), 'category');
}

function ra_plans($con): array
{
    return array_column(ra_q($con, "SELECT DISTINCT category_type FROM student_category_history WHERE category_type IS NOT NULL AND category_type <> '' ORDER BY 1"), 'category_type');
}

/** Students with an ID card order still waiting for payment: student_id => "Unpaid (New, Ordered)". */
function ra_unpaid_id_cards($con, array $ids): array
{
    // Same as the ID card order page (icom.php): a card marked Reissue, payment Unpaid, in a batch that is still open
    // (status Pending). New cards, paid / part-paid / waived cards and batches already ordered are not counted.
    if (!$ids) return [];
    $out = [];
    foreach (ra_q($con, "SELECT o.student_id, COALESCE(NULLIF(b.batch_name, ''), b.batch_id) AS batch FROM id_card_orders o
            JOIN id_card_batches b ON b.batch_id = o.batch_id
            WHERE o.student_id = ANY($1::text[]) AND b.status = 'Pending'
              AND LOWER(TRIM(COALESCE(o.order_type, ''))) = 'reissue' AND LOWER(TRIM(COALESCE(o.payment_status, ''))) = 'unpaid'
            ORDER BY b.created_date DESC NULLS LAST", [fl_pg_array($ids)]) as $x)
        $out[$x['student_id']] = $out[$x['student_id']] ?? ('Reissue unpaid · ' . $x['batch']);
    return $out;
}

/**
 * Monthly Fee / Admission Fee paid AFTER $paidBy for months that count towards the due up to $feesYm
 * (the month itself and the earlier months it carries). Adding this back gives the due as it stood on $paidBy.
 */
function ra_paid_after($con, array $students, string $feesYm, string $paidBy): array
{
    if (!$students) return [];
    $doa = [];
    foreach ($students as $s) $doa[$s['student_id']] = date('Y-m', strtotime($s['doa']));
    $from = fl_carry_start($feesYm);
    $out = [];
    foreach (ra_q($con, "SELECT p.student_id, p.month, p.academic_year, p.amount FROM fee_payments p JOIN fee_categories fc ON fc.id = p.category_id
            WHERE p.student_id = ANY($1::text[]) AND fc.category_name = ANY($2::text[]) AND p.collection_date::date > $3::date",
            [fl_pg_array(array_keys($doa)), fl_pg_array(FL_CORE), $paidBy]) as $p) {
        $t = strtotime('1 ' . $p['month'] . ' ' . $p['academic_year']);
        if (!$t) continue;
        $ym = date('Y-m', $t);
        if ($ym < $from || $ym > $feesYm || $ym < $doa[$p['student_id']]) continue;
        $out[$p['student_id']] = ($out[$p['student_id']] ?? 0) + (float)$p['amount'];
    }
    return $out;
}

/**
 * The check. Returns ['rows' => [...], 'counts' => [...]]; each row:
 *   id, name, class, category, type ("LKG/Premium"), plan, att (% or null), due (up to the fees month), idcard (text or ''),
 *   rule (rule set name or null), status: eligible | not_eligible_category | no_rule | attendance | plan | fees | id_card,
 *   fails (every check that failed), id_only (true when the ID card is the only thing that stops the student)
 */
function ra_check($con, string $rationYm, string $attFrom, string $attTo, string $feesYm, string $centre = '', array $waived = [], ?string $paidBy = null, array $overrides = []): array
{
    $sets = ra_rule_sets($con);
    $catRule = ra_category_rules($con);
    [$ry, $rm] = explode('-', $rationYm);
    [$fy, $fm] = explode('-', $feesYm);
    $base = ['status' => 'Active', 'year' => $ry, 'month' => $rm];
    if ($centre !== '') $base['location'] = $centre;
    $students = fl_fetch_students($con, $base);
    $students = array_values(array_filter($students, fn($s) => $s['filterstatus'] === 'Active'));
    $ids = array_column($students, 'student_id');
    // plan in the ration month, and dues up to the fees month
    $planRows = [];
    foreach (fl_compute($con, $students, $ry, $rm) as $r) $planRows[$r['student_id']] = $r;
    $dueRows = $planRows;
    if ($feesYm !== $rationYm) {
        $dueRows = [];
        foreach (fl_compute($con, $students, $fy, $fm) as $r) $dueRows[$r['student_id']] = $r;
    }
    $late = $paidBy ? ra_paid_after($con, $students, $feesYm, $paidBy) : [];   // paid after the "paid by" date: still counted as due
    $idc = ra_unpaid_id_cards($con, $ids);
    $waived = array_flip($waived);
    $rows = []; $counts = ['all' => 0, 'eligible' => 0, 'overridden' => 0, 'attendance' => 0, 'plan' => 0, 'fees' => 0, 'id_card' => 0, 'not_eligible_category' => 0, 'no_rule' => 0, 'id_only' => 0, 'waived' => 0];
    foreach ($students as $s) {
        $sid = $s['student_id'];
        $pr = $planRows[$sid] ?? [];
        $row = ['id' => $sid, 'name' => $s['studentname'], 'class' => $s['class'], 'category' => $s['category'],
                'type' => !empty($pr['no_active_plan']) ? '' : html_entity_decode((string)($pr['student_type'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'plan' => $pr['plan_type'] ?? '', 'att' => null, 'due' => round((float)($dueRows[$sid]['due_amount'] ?? 0) + ($late[$sid] ?? 0), 2), 'paid_late' => round($late[$sid] ?? 0, 2),
                'idcard' => $idc[$sid] ?? '', 'rule' => null, 'fails' => [], 'id_only' => false, 'waived' => isset($waived[$sid]), 'override' => null, 'was' => null];
        // marked eligible by hand (with remarks): the checks still run and are shown, the result becomes eligible
        $mark = function (array $row) use ($overrides, &$counts) {
            if ($row['status'] === 'eligible' || !isset($overrides[$row['id']])) return $row;
            $counts[$row['status']]--; $counts['eligible']++; $counts['overridden']++;
            return ['override' => $overrides[$row['id']], 'was' => $row['status'], 'status' => 'eligible'] + $row;
        };
        $counts['all']++;
        if (!array_key_exists($s['category'], $catRule)) { $row['status'] = 'no_rule'; $counts['no_rule']++; $rows[] = $mark($row); continue; }
        $set = $catRule[$s['category']] !== null ? ($sets[$catRule[$s['category']]] ?? null) : null;
        if (!$set) { $row['status'] = 'not_eligible_category'; $counts['not_eligible_category']++; $rows[] = $mark($row); continue; }
        $row['rule'] = $set['name'];
        [$pct] = rc_attendance($con, $sid, $attFrom, $attTo);
        $row['att'] = $pct;
        if ($pct === null || $pct < $set['min_attendance']) $row['fails'][] = 'attendance';
        if ($set['plans'] && !in_array($row['plan'], $set['plans'], true)) $row['fails'][] = 'plan';
        if ($set['require_fees'] && $row['due'] > 0.009) $row['fails'][] = 'fees';
        $idFail = $set['require_id_card'] && $row['idcard'] !== '';
        if ($idFail && !$row['waived']) $row['fails'][] = 'id_card';
        $row['id_only'] = $idFail && count(array_diff($row['fails'], ['id_card'])) === 0;   // only the ID card stands in the way
        if ($row['id_only']) $counts['id_only']++;
        if ($idFail && $row['waived'] && !array_diff($row['fails'], ['id_card'])) $counts['waived']++;
        $row['status'] = $row['fails'] ? $row['fails'][0] : 'eligible';
        $counts[$row['status']]++;
        $rows[] = $mark($row);
    }
    usort($rows, fn($a, $b) => [$a['status'] !== 'eligible', $a['class'], $a['name']] <=> [$b['status'] !== 'eligible', $b['class'], $b['name']]);
    return ['rows' => $rows, 'counts' => $counts];
}

/** The ration notice text in the organisation's usual Hindi wording, with the eligible students' table. */
/** Time "HH:MM" (24 h) → "4:00 PM" / "शाम 4:00"; anything else is used as typed. */
function ra_time_text(string $t, string $lang): string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) || (int)$m[1] > 23) return $t;
    $H = (int)$m[1]; $h12 = $H % 12 ?: 12;
    if ($lang === 'en') return $h12 . ':' . $m[2] . ' ' . ($H < 12 ? 'AM' : 'PM');
    $part = $H < 12 ? 'सुबह' : ($H < 16 ? 'दोपहर' : ($H < 19 ? 'शाम' : 'रात'));
    return $part . ' ' . $h12 . ':' . $m[2];
}

/** The ration notice text, in Hindi ('hi', the usual one) or English ('en'), with the table of eligible students. */
function ra_notice_body(string $rationYm, string $distDate, string $distTime, array $eligible, string $lang = 'hi'): string
{
    $e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    $table = function () use ($eligible, $e) {
        $t = '<table><thead><tr><th>Student ID</th><th>Name</th><th>Class</th><th>Type</th><th>Attendance</th></tr></thead><tbody>';
        foreach ($eligible as $r) {
            $att = $r['att'] === null ? '' : rtrim(rtrim(number_format((float)$r['att'], 2, '.', ''), '0'), '.') . '%';
            $t .= '<tr><td>' . $e($r['id']) . '</td><td>' . $e($r['name']) . '</td><td>' . $e($r['class']) . '</td><td>' . $e($r['type']) . '</td><td style="text-align:right">' . $e($att) . '</td></tr>';
        }
        return $t . '</tbody></table>';
    };
    if ($lang === 'en') {
        $ts = strtotime($distDate) ?: time();
        $when = date('l, j F Y', $ts) . ($distTime !== '' ? ' at ' . ra_time_text($distTime, 'en') : '');
        return '<p><b>Dear Parents,</b></p>'
            . '<p>This is to inform all parents that the ration for the month of ' . $e(date('F Y', strtotime($rationYm . '-01'))) . ' will be distributed on <b>' . $e($when) . '</b>.</p>'
            . '<p>The following students will receive the ration:</p>' . $table()
            . '<p>All concerned parents are requested to be present on the given date and time to collect their child\'s ration.</p><p>Thank you.</p>';
    }
    $distTime = $distTime !== '' ? ra_time_text($distTime, 'hi') : '';
    $hiMonths = ['जनवरी', 'फरवरी', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुलाई', 'अगस्त', 'सितंबर', 'अक्टूबर', 'नवंबर', 'दिसंबर'];
    $hiDays = ['रविवार', 'सोमवार', 'मंगलवार', 'बुधवार', 'गुरुवार', 'शुक्रवार', 'शनिवार'];
    $mon = $hiMonths[(int)substr($rationYm, 5, 2) - 1];
    $ts = strtotime($distDate) ?: time();
    $dd = (int)date('j', $ts) . ' ' . $hiMonths[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts) . ' (' . $hiDays[(int)date('w', $ts)] . ')';
    $time = $distTime !== '' ? ' को ' . $e($distTime) . ' बजे' : ' को';
    $h = '<p><b>प्रिय अभिभावकगण,</b></p>';
    $h .= '<p>सभी अभिभावकों को सूचित किया जाता है कि ' . $mon . ' माह का राशन दिनांक ' . $e($dd) . $time . ' वितरित किया जाएगा।</p>';
    $h .= '<p>जिन बच्चों को राशन प्राप्त होगा, उनके नाम निम्नलिखित हैं:</p>';
    $h .= $table();
    $h .= '<p>सभी संबंधित अभिभावकों से अनुरोध है कि कृपया निर्धारित दिनांक एवं समय पर उपस्थित होकर अपने बच्चे का राशन प्राप्त करें।</p><p>धन्यवाद।</p>';
    return $h;
}
