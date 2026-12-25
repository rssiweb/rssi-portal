<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Enquiry portal: parents who visit the centre to ask (enquiry) or to take admission (parent_admissions).
 *
 * Flow:  Active  ->  Admin workflow  ->  Closed
 *   - Anyone can add a record. The person who added it can edit it while it is Active
 *     and mark it completed (system entry done), which sends it to Admin workflow.
 *   - Admin can send records back to Active, or close them (with an optional remark). Closed records are read-only.
 * Everything for the chosen academic year (April to March, by the date the record was added) is loaded at once.
 */
$user_id = $associatenumber;
$isAdmin = (($role ?? '') === 'Admin');
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

/**
 * 12-digit reference number from id + created_at, so neighbouring ids look unrelated.
 * Example: id=194, created_at=2025-07-01 15:02:21.310336 -> 310336491000
 */
function build_ref_number($id, $created_at)
{
    $parts = explode('.', (string) $created_at);
    $micro = isset($parts[1]) ? preg_replace('/\D/', '', $parts[1]) : '';
    $micro = str_pad(substr($micro, 0, 6), 6, '0', STR_PAD_LEFT);
    $rev = str_pad(strrev((string) (int) $id), 7, '0', STR_PAD_LEFT);
    return substr($micro . $rev, 0, 12);
}

/** Posted ids as a Postgres array literal "{3,7,9}", or null. */
function pg_int_array($values)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) $values), fn($v) => $v > 0)));
    return $ids ? '{' . implode(',', $ids) . '}' : null;
}

/* ---------- Academic year ---------- */
$current_ay = ((int) date('n') >= 4) ? (int) date('Y') : (int) date('Y') - 1;
$ay = isset($_REQUEST['academic_year']) ? (int) $_REQUEST['academic_year'] : $current_ay;
if ($ay < $current_ay - 10 || $ay > $current_ay) $ay = $current_ay;
$tabParam = in_array($_REQUEST['tab'] ?? '', ['active', 'admin', 'archive'], true) ? $_REQUEST['tab'] : 'active';

function ep_back(string $kind, string $msg, ?string $tab = null): void
{
    global $ay, $tabParam;
    $_SESSION['ep_flash'] = [$kind, $msg];
    header('Location: enquiry_portal.php?' . http_build_query(['academic_year' => $ay, 'tab' => $tab ?? $tabParam]));
    exit;
}

/** True when parent_admissions has the fee-detail columns (migrations/parent_admissions_fee_details.sql). */
function ep_has_split($con): bool
{
    static $yes = null;
    if ($yes === null) {
        $r = @pg_query($con, "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'parent_admissions'
                              AND column_name IN ('cash_amount', 'online_amount', 'location_id', 'plan', 'gross_fee', 'discount_type', 'discount_value')");
        $yes = $r && (int) pg_fetch_result($r, 0, 0) === 7;
    }
    return $yes;
}

/**
 * The fee from the fee plan (fee_structure, the same table the fee portal bills from) for a class, plan and centre
 * on a date: every structured fee (Admission Fee, Monthly Fee, ...) that applies in the admission month.
 * Rows for the chosen centre are used; if that centre has none, the rows with no centre.
 * Returns ['total' => float, 'lines' => [[name, amount], ...], 'general' => bool] or null when the plan has no fee.
 */
function ep_plan_fee($con, ?string $classValue, ?string $plan, ?int $locationId, string $date): ?array
{
    if (!$classValue || !$plan) return null;
    $r = @pg_query_params($con, "
        SELECT fc.category_name, fs.amount, fs.location_id
        FROM fee_structure fs JOIN fee_categories fc ON fc.id = fs.category_id
        WHERE fs.class = $1 AND fs.student_type = $2 AND COALESCE(fc.category_type, 'structured') = 'structured'
          AND fs.effective_from <= $3::date AND (fs.effective_until IS NULL OR fs.effective_until >= $3::date)
          AND (fs.location_id = $4 OR fs.location_id IS NULL)
        ORDER BY fc.id", [$classValue, $plan, $date, $locationId]);
    $rows = $r ? (pg_fetch_all($r) ?: []) : [];
    $here = array_filter($rows, fn($x) => $x['location_id'] !== null && (int) $x['location_id'] === $locationId);
    $use = $here ?: array_filter($rows, fn($x) => $x['location_id'] === null);
    if (!$use) return null;
    $lines = array_map(fn($x) => [$x['category_name'], (float) $x['amount']], array_values($use));
    return ['total' => array_sum(array_column($lines, 1)), 'lines' => $lines, 'general' => !$here];
}

/** Digits only, last 10 (Indian mobile without +91 / 0). */
function ep_mobile10($m): string
{
    $d = preg_replace('/\D/', '', (string) $m);
    return strlen($d) > 10 ? substr($d, -10) : $d;
}

/**
 * Read and check the form. A family can bring several children: the family part (visit type, mobile, address,
 * family size, income, how the fee was paid, notes) is shared, and each child gets their own record and reference number.
 * Returns [list of value arrays, one per child, error or null].
 */
function ep_read_form(bool $split = true, bool $isNew = true): array
{
    global $con;
    $t = fn($k) => trim((string) ($_POST[$k] ?? ''));
    $common = [
        'mobile' => ep_mobile10($t('mobile')),
        'current_address' => $t('current_address') ?: null,
        'visit_type' => $t('visit_type'),
        'remarks' => $t('remarks') ?: null,
        'family_member_count' => null, 'monthly_income' => null, 'fees_submission_date' => null,
        'fees_month' => null, 'payment_mode' => null, 'transaction_id' => null, 'cash_amount' => null, 'online_amount' => null,
        'location_id' => null,
    ];
    if (!preg_match('/^\d{10}$/', $common['mobile'])) return [[], 'Enter a 10-digit mobile number.'];
    if (!in_array($common['visit_type'], ['inquiry', 'taking admission'], true)) return [[], 'Choose whether this is an enquiry or an admission.'];
    $adm = $common['visit_type'] === 'taking admission';
    if ($adm) {
        foreach (['family_member_count', 'monthly_income', 'fees_submission_date', 'fees_month', 'payment_mode', 'transaction_id'] as $k) $common[$k] = $t($k) !== '' ? $t($k) : null;
        if (!$common['family_member_count'] || !ctype_digit((string) $common['family_member_count']) || $common['family_member_count'] < 1) return [[], 'Enter the number of family members.'];
        if ($common['monthly_income'] === null || !is_numeric($common['monthly_income']) || $common['monthly_income'] < 0) return [[], 'Enter the monthly family income.'];
        if (!$common['fees_submission_date'] || !DateTime::createFromFormat('Y-m-d', $common['fees_submission_date'])) return [[], 'Enter the date the fee was paid.'];
        if (!$common['fees_month'] || !preg_match('/^\d{4}-\d{2}$/', $common['fees_month'])) return [[], 'Choose the fee month.'];
        // Nothing paid now (every child's "Paid now" is 0): there is no payment mode to record
        $paidNow = 0.0;
        foreach ((array) ($_POST['children'] ?? []) as $k) if (is_array($k)) $paidNow += (float) ($k['deposited_amount'] ?? 0);
        if ($paidNow <= 0) {
            $common['payment_mode'] = $common['transaction_id'] = null;
        } else {
            if (!in_array($common['payment_mode'], $split ? ['cash', 'online', 'both'] : ['cash', 'online'], true)) return [[], 'Choose how the fee was paid.'];
            if ($common['payment_mode'] !== 'cash' && !$common['transaction_id']) return [[], 'Enter the transaction ID of the online payment.'];
            if ($common['payment_mode'] === 'cash') $common['transaction_id'] = null;
        }
        if ($split) {
            $common['location_id'] = $t('location_id') !== '' ? (int) $t('location_id') : null;
            if (!$common['location_id']) return [[], 'Choose the centre the child is joining.'];
        }
        if ($common['payment_mode'] === 'both') {
            // part cash, part online: recorded once for the family; each child keeps just their total paid
            $cash = $t('cash_amount');
            $online = $t('online_amount');
            if ($cash === '' || !is_numeric($cash) || $cash <= 0 || $online === '' || !is_numeric($online) || $online <= 0) return [[], 'Enter how much was paid in cash and how much online.'];
            $common['cash_amount'] = round((float) $cash, 2);
            $common['online_amount'] = round((float) $online, 2);
        }
    }

    $kids = array_values(array_filter((array) ($_POST['children'] ?? []), 'is_array'));
    if (!$kids) return [[], 'Add at least one child.'];
    if (count($kids) > 10) return [[], 'Up to 10 children can be added at once.'];
    $out = [];
    foreach ($kids as $i => $k) {
        $c = fn($f) => trim((string) ($k[$f] ?? ''));
        $who = count($kids) > 1 ? ' (child ' . ($i + 1) . ')' : '';
        $v = $common + [
            'name' => $c('name'),
            'class_id' => $c('class_id') !== '' ? (int) $c('class_id') : null,
            'date_of_birth' => $c('date_of_birth'),
            'aadhar_submitted_by' => $c('aadhar_submitted_by') ?: null,
            'aadhar_number' => preg_replace('/\s+/', '', $c('aadhar_number')) ?: null,
            'previous_school' => $c('previous_school') ?: null,
            'total_fee' => null, 'deposited_amount' => null, 'due_amount' => null,
            'plan' => null, 'gross_fee' => null, 'discount_type' => null, 'discount_value' => null,
        ];
        if ($v['name'] === '') return [[], "Enter the child's name$who."];
        $dob = DateTime::createFromFormat('Y-m-d', $v['date_of_birth']);
        if (!$dob || $dob->format('Y-m-d') !== $v['date_of_birth'] || $v['date_of_birth'] > date('Y-m-d')) return [[], "Enter a valid date of birth$who."];
        if ($v['aadhar_submitted_by'] !== null && !in_array($v['aadhar_submitted_by'], ['self', 'mother', 'father', 'legal guardian'], true)) return [[], "Choose whose Aadhaar was submitted$who."];
        if ($v['aadhar_number'] !== null && !preg_match('/^\d{12}$/', $v['aadhar_number'])) return [[], "Aadhaar number must be 12 digits$who."];
        if ($adm) {
            $v['total_fee'] = $c('total_fee');
            $v['deposited_amount'] = $c('deposited_amount');
            if ($split) {
                // Fee from the fee plan for class + plan + centre, then the discount (₹ or %)
                $v['plan'] = $c('plan') ?: null;
                if (!$v['plan']) return [[], "Choose the plan$who."];
                $cv = null;
                if ($v['class_id']) {
                    $cr = pg_query_params($con, "SELECT value FROM school_classes WHERE id = $1", [$v['class_id']]);
                    $cv = $cr && pg_num_rows($cr) ? pg_fetch_result($cr, 0, 0) : null;
                }
                if (!$cv) return [[], "Choose the class$who, so the fee can be taken from the fee plan."];
                $fee = ep_plan_fee($con, $cv, $v['plan'], $common['location_id'], $common['fees_submission_date'] ?: date('Y-m-d'));
                if ($fee) $gross = $fee['total'];
                else {
                    // only plans set up for this class and centre may be chosen, when there are any
                    $any = pg_query_params($con, "SELECT 1 FROM fee_structure WHERE class = $1 AND (location_id = $2 OR location_id IS NULL)
                        AND effective_from <= $3::date AND (effective_until IS NULL OR effective_until >= $3::date) LIMIT 1",
                        [$cv, $common['location_id'], $common['fees_submission_date'] ?: date('Y-m-d')]);
                    if ($any && pg_num_rows($any)) return [[], "The plan “{$v['plan']}” has no fee for this class at this centre$who. Choose one of the plans offered."];
                    // no fee set for this class/plan/centre yet: the amount typed in is used
                    $gross = $c('gross_fee');
                    if ($gross === '' || !is_numeric($gross) || $gross < 0) return [[], "There is no fee in the fee plan for this class, plan and centre$who. Enter the fee by hand, or add it in Fee Structure Management."];
                    $gross = (float) $gross;
                }
                $dt = $c('discount_type');
                $dv = $c('discount_value');
                $disc = 0.0;
                if ($dv !== '' && (float) $dv > 0) {
                    if (!in_array($dt, ['amount', 'percent'], true) || !is_numeric($dv)) return [[], "Choose ₹ or % for the discount$who."];
                    if ($dt === 'percent' && $dv > 100) return [[], "A discount cannot be more than 100%$who."];
                    $disc = $dt === 'percent' ? round($gross * $dv / 100, 2) : round((float) $dv, 2);
                    if ($disc > $gross) return [[], "The discount cannot be more than the fee$who."];
                    $v['discount_type'] = $dt;
                    $v['discount_value'] = round((float) $dv, 2);
                }
                $v['gross_fee'] = round($gross, 2);
                $v['total_fee'] = (string) round($gross - $disc, 2);
            }
            if ($v['total_fee'] === '' || !is_numeric($v['total_fee']) || $v['total_fee'] < 0) return [[], "Enter the total fee$who."];
            if ($v['deposited_amount'] === '' || !is_numeric($v['deposited_amount']) || $v['deposited_amount'] < 0) return [[], "Enter the amount paid$who."];
            if ((float) $v['deposited_amount'] > (float) $v['total_fee']) return [[], "The amount paid cannot be more than the total fee$who."];
            $v['due_amount'] = round((float) $v['total_fee'] - (float) $v['deposited_amount'], 2);
        }
        $out[] = $v;
    }
    if ($common['payment_mode'] === 'both') {
        $paid = array_sum(array_map(fn($v) => (float) $v['deposited_amount'], $out));
        $split = $common['cash_amount'] + $common['online_amount'];
        if ($isNew && abs($split - $paid) >= 1) return [[], 'Cash ₹' . number_format($common['cash_amount']) . ' + online ₹' . number_format($common['online_amount']) . ' = ₹' . number_format($split) . ', but the amount paid for ' . (count($out) > 1 ? 'the children adds up to' : 'the child is') . ' ₹' . number_format($paid) . '. Please make them match.'];
        if (!$isNew && $split + 1 < $paid) return [[], 'Cash plus online (₹' . number_format($split) . ') cannot be less than the amount paid for this child (₹' . number_format($paid) . ').'];
    }
    return [$out, null];
}

/** Normalised name for comparing: lower case letters and single spaces. */
function ep_norm_name($s): string
{
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z ]/', '', strtolower((string) $s))));
}

/** 2 = same name, 1 = close (small spelling difference, or first name the same), 0 = different. */
function ep_name_score($a, $b): int
{
    $a = ep_norm_name($a);
    $b = ep_norm_name($b);
    if ($a === '' || $b === '') return 0;
    if ($a === $b || str_replace(' ', '', $a) === str_replace(' ', '', $b)) return 2;
    if (levenshtein($a, $b) <= 2) return 1;
    $fa = explode(' ', $a)[0];
    $fb = explode(' ', $b)[0];
    if ($fa === $fb && strlen($fa) >= 3) return 1;
    return 0;
}

/**
 * Admin check for records in Admin workflow: is the child in the student list (rssimyprofile_student),
 * and is the amount paid in the fee portal (fee_payments)?
 *   exact   - student found by mobile and name (or close name + same date of birth), and a payment of the same amount
 *             (or with the same transaction ID) near the fee date
 *   review  - something was found but does not fully match; the reasons say what to check
 *   missing - no student found
 *   na      - enquiry, nothing to check
 * Also returns students by mobile, used for "enquiries that joined".
 */
function ep_system_check($con, array $records): array
{
    $mobiles = [];
    $names = [];
    foreach ($records as $r) {
        if ($r['mobile']) $mobiles[ep_mobile10($r['mobile'])] = 1;
        if ($r['state'] === 'admin' && $r['visit'] === 'taking admission') $names[ep_norm_name($r['name'])] = 1;
    }
    $students = [];
    if ($mobiles || $names) {
        $sr = @pg_query_params($con, "
            SELECT student_id, studentname, class, doa, dateofbirth, filterstatus,
                   RIGHT(regexp_replace(COALESCE(contact, ''), '\\D', '', 'g'), 10) AS m1,
                   RIGHT(regexp_replace(COALESCE(alternate_number, ''), '\\D', '', 'g'), 10) AS m2,
                   RIGHT(regexp_replace(COALESCE(emergency_contact_number, ''), '\\D', '', 'g'), 10) AS m3
            FROM rssimyprofile_student
            WHERE RIGHT(regexp_replace(COALESCE(contact, ''), '\\D', '', 'g'), 10) = ANY($1::text[])
               OR RIGHT(regexp_replace(COALESCE(alternate_number, ''), '\\D', '', 'g'), 10) = ANY($1::text[])
               OR RIGHT(regexp_replace(COALESCE(emergency_contact_number, ''), '\\D', '', 'g'), 10) = ANY($1::text[])
               OR trim(regexp_replace(regexp_replace(lower(studentname), '[^a-z ]', '', 'g'), '\\s+', ' ', 'g')) = ANY($2::text[])",
            ['{' . implode(',', array_map(fn($m) => '"' . $m . '"', array_keys($mobiles))) . '}',
             '{' . implode(',', array_map(fn($n) => '"' . str_replace('"', '', $n) . '"', array_keys($names))) . '}']);
        foreach (($sr ? pg_fetch_all($sr) : []) ?: [] as $s) $students[] = $s;
    }
    $byMobile = [];
    foreach ($students as $s) foreach (['m1', 'm2', 'm3'] as $k) if (strlen($s[$k]) === 10) $byMobile[$s[$k]][$s['student_id']] = $s;

    $checks = [];
    $want = [];   // student ids whose payments we need
    foreach ($records as $r) {
        if ($r['state'] !== 'admin') continue;
        if ($r['visit'] !== 'taking admission') {
            $checks[$r['id']] = ['status' => 'na', 'reasons' => ['Enquiry: there is no admission or fee to check.']];
            continue;
        }
        $m = ep_mobile10($r['mobile']);
        $best = null;
        $bestScore = -1;
        foreach ($students as $s) {
            $phone = in_array($m, [$s['m1'], $s['m2'], $s['m3']], true);
            $name = ep_name_score($r['name'], $s['studentname']);
            $dob = $r['dob'] && $s['dateofbirth'] && $r['dob'] === $s['dateofbirth'];
            if (!$phone && !($name === 2 && $dob)) continue;
            $score = ($phone ? 4 : 0) + $name * 2 + ($dob ? 1 : 0);
            if ($score > $bestScore) { $bestScore = $score; $best = ['s' => $s, 'phone' => $phone, 'name' => $name, 'dob' => $dob]; }
        }
        $checks[$r['id']] = ['best' => $best];
        if ($best) $want[$best['s']['student_id']] = 1;
    }

    $pays = [];
    if ($want) {
        $pr = @pg_query_params($con, "SELECT student_id, amount, transaction_id, collection_date, month, academic_year, payment_type
            FROM fee_payments WHERE student_id = ANY($1::text[]) ORDER BY collection_date",
            ['{' . implode(',', array_map(fn($x) => '"' . str_replace('"', '', $x) . '"', array_keys($want))) . '}']);
        foreach (($pr ? pg_fetch_all($pr) : []) ?: [] as $p) $pays[$p['student_id']][] = $p;
    }

    foreach ($records as $r) {
        if (!array_key_exists('best', $checks[$r['id']] ?? [])) continue;
        $b = $checks[$r['id']]['best'];
        $res = ['status' => 'missing', 'reasons' => [], 'student' => null, 'payments' => []];
        if (!$b) {
            $res['reasons'][] = 'No student with this mobile number, or with the same name and date of birth, is in the student list yet.';
            $checks[$r['id']] = $res;
            continue;
        }
        $s = $b['s'];
        $res['student'] = ['id' => $s['student_id'], 'name' => $s['studentname'], 'class' => $s['class'], 'doa' => $s['doa'], 'dob' => $s['dateofbirth'], 'status' => $s['filterstatus']];
        $studentOk = $b['phone'] && ($b['name'] === 2 || ($b['name'] === 1 && $b['dob']));
        if (!$b['phone']) $res['reasons'][] = 'Found by name and date of birth, but the mobile number is different.';
        elseif ($b['name'] === 0) $res['reasons'][] = 'Same mobile number, but the name is different (' . $s['studentname'] . '). It may be a sibling.';
        elseif ($b['name'] === 1 && !$b['dob']) $res['reasons'][] = 'Same mobile number and a similar name (' . $s['studentname'] . '). Check the spelling.';
        if ($r['dob'] && $s['dateofbirth'] && $r['dob'] !== $s['dateofbirth']) $res['reasons'][] = 'Date of birth differs: ' . date('d M Y', strtotime($s['dateofbirth'])) . ' in the student list.';

        // Fee: a payment near the fee date with the same amount, or the same transaction ID
        $paid = round((float) $r['paid'], 2);
        $base = strtotime($r['fee_date'] ?: substr((string) $r['at'], 0, 10));
        $near = array_values(array_filter($pays[$s['student_id']] ?? [], fn($p) => abs(strtotime(substr($p['collection_date'], 0, 10)) - $base) <= 45 * 86400));
        $res['payments'] = array_map(fn($p) => ['amount' => (float) $p['amount'], 'date' => substr($p['collection_date'], 0, 10), 'txn' => $p['transaction_id'], 'month' => $p['month'], 'type' => $p['payment_type']], $near);
        $txnHit = $r['txn'] && array_filter($near, fn($p) => $p['transaction_id'] && strcasecmp(trim($p['transaction_id']), trim($r['txn'])) === 0);
        $amtHit = array_filter($near, fn($p) => abs((float) $p['amount'] - $paid) < 1);
        $sumHit = $near && abs(array_sum(array_map(fn($p) => (float) $p['amount'], $near)) - $paid) < 1;
        // part cash, part online: the transaction ID covers only the online part, so the amounts must add up
        if ($r['mode'] === 'both') $txnHit = false;
        if ($paid <= 0) $feeOk = true;
        elseif ($txnHit || $amtHit || $sumHit) $feeOk = true;
        else {
            $feeOk = false;
            $res['reasons'][] = $near
                ? 'Payments found near the fee date (₹' . number_format(array_sum(array_map(fn($p) => (float) $p['amount'], $near))) . ') do not add up to ₹' . number_format($paid) . '.'
                : 'No payment found in the fee portal within 45 days of ' . date('d M Y', $base) . '.';
        }
        $res['status'] = ($studentOk && $feeOk && count($res['reasons']) === 0) ? 'exact' : 'review';
        if ($res['status'] === 'exact') $res['reasons'][] = 'Student ' . $s['student_id'] . ' found' . ($paid > 0 ? ', and ₹' . number_format($paid) . ' is recorded in the fee portal.' : '. No fee was paid at admission.');
        $checks[$r['id']] = $res;
    }
    return [$checks, $byMobile];
}

/* ---------- Actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $one = isset($_POST['record_id']) ? (int) $_POST['record_id'] : 0;
    $ids = pg_int_array($_POST['record_ids'] ?? ($one ? [$one] : []));
    $cols = ['name', 'class_id', 'mobile', 'current_address', 'aadhar_submitted_by', 'aadhar_number', 'previous_school', 'family_member_count', 'monthly_income',
        'visit_type', 'fees_submission_date', 'total_fee', 'deposited_amount', 'due_amount', 'fees_month', 'payment_mode', 'transaction_id', 'remarks', 'date_of_birth'];
    $split = ep_has_split($con);
    if ($split) array_push($cols, 'cash_amount', 'online_amount', 'location_id', 'plan', 'gross_fee', 'discount_type', 'discount_value');

    if (isset($_POST['submit_admission'])) {
        [$list, $err] = ep_read_form($split);
        if ($err) ep_back('danger', $err);
        $ph = implode(', ', array_map(fn($i) => '$' . $i, range(1, count($cols) + 1)));
        pg_query($con, "BEGIN");
        $refs = [];
        foreach ($list as $v) {
            $vals = array_map(fn($c) => $v[$c], $cols);
            $vals[] = $user_id;
            // clock_timestamp(): each child gets its own time inside the transaction, so reference numbers do not look alike
            $r = @pg_query_params($con, "INSERT INTO parent_admissions (" . implode(', ', $cols) . ", created_by, created_at) VALUES ($ph, clock_timestamp()) RETURNING id, created_at", $vals);
            if (!$r) {
                $dbErr = pg_last_error($con);
                error_log('enquiry_portal insert: ' . $dbErr);
                pg_query($con, "ROLLBACK");
                if (str_contains($dbErr, 'payment_mode_check')) ep_back('danger', '"Part cash, part online" cannot be saved yet: the database needs migrations/parent_admissions_payment_mode_both.sql. Save it as Cash or Online for now.');
                ep_back('danger', 'The record could not be saved. Please try again.');
            }
            $row = pg_fetch_assoc($r);
            $refs[] = $v['name'] . ' (' . build_ref_number($row['id'], $row['created_at']) . ')';
        }
        pg_query($con, "COMMIT");
        $what = $list[0]['visit_type'] === 'inquiry' ? 'Enquiry' : 'Admission';
        ep_back('success', count($refs) === 1
            ? "$what saved for {$refs[0]}."
            : "$what saved for " . count($refs) . ' children, each with their own reference number: ' . implode(', ', $refs) . '.', 'active');
    }

    if (isset($_POST['update_record'])) {
        [$list, $err] = ep_read_form($split, false);
        if ($err) ep_back('danger', $err);
        $v = $list[0];
        $set = [];
        $vals = [];
        foreach ($cols as $i => $c) {
            $set[] = "$c = $" . ($i + 1);
            $vals[] = $v[$c];
        }
        $vals[] = $one;
        $vals[] = $user_id;
        $n = count($vals);
        $r = @pg_query_params($con, "UPDATE parent_admissions SET " . implode(', ', $set) . ", updated_at = NOW()
            WHERE id = $" . ($n - 1) . " AND created_by = $$n AND is_closed = FALSE AND (system_process_completed = FALSE OR system_process_completed IS NULL)", $vals);
        if (!$r) {
            error_log('enquiry_portal update: ' . pg_last_error($con));
            ep_back('danger', 'The record could not be saved. Please try again.');
        }
        ep_back(pg_affected_rows($r) ? 'success' : 'warning', pg_affected_rows($r) ? 'Changes saved for ' . $v['name'] . '.' : 'Only the person who added a record can edit it, and only while it is Active.');
    }

    if (isset($_POST['mark_completed']) || isset($_POST['bulk_mark_completed'])) {
        if (!$ids) ep_back('warning', 'No records were selected.');
        $r = pg_query_params($con, "UPDATE parent_admissions SET system_process_completed = TRUE
            WHERE id = ANY($1::bigint[]) AND created_by = $2 AND is_closed = FALSE", [$ids, $user_id]);
        $n = $r ? pg_affected_rows($r) : 0;
        ep_back($n ? 'success' : 'warning', $n ? "$n record" . ($n == 1 ? '' : 's') . ' sent to Admin workflow.' : 'Nothing changed. You can only complete records you added.');
    }

    if (isset($_POST['move_to_active']) || isset($_POST['bulk_move_to_active'])) {
        if (!$isAdmin) ep_back('danger', 'Only admins can do this.');
        if (!$ids) ep_back('warning', 'No records were selected.');
        $r = pg_query_params($con, "UPDATE parent_admissions SET system_process_completed = FALSE WHERE id = ANY($1::bigint[]) AND is_closed = FALSE", [$ids]);
        $n = $r ? pg_affected_rows($r) : 0;
        ep_back($n ? 'success' : 'warning', "$n record" . ($n == 1 ? '' : 's') . ' moved back to Active.');
    }

    if (isset($_POST['close_record']) || isset($_POST['bulk_close'])) {
        if (!$isAdmin) ep_back('danger', 'Only admins can close records.');
        if (!$ids) ep_back('warning', 'No records were selected.');
        $remarks = trim((string) ($_POST['close_remarks'] ?? '')) ?: null;
        $r = pg_query_params($con, "UPDATE parent_admissions SET is_closed = TRUE, closed_by = $1, closed_at = NOW(), close_remarks = $2
            WHERE id = ANY($3::bigint[]) AND is_closed = FALSE AND system_process_completed = TRUE", [$user_id, $remarks, $ids]);
        $n = $r ? pg_affected_rows($r) : 0;
        ep_back($n ? 'success' : 'warning', $n ? "$n record" . ($n == 1 ? '' : 's') . ' closed.' : 'Nothing changed. Only records in Admin workflow can be closed.');
    }
    ep_back('warning', 'Nothing was changed.');
}

$flash = $_SESSION['ep_flash'] ?? null;
unset($_SESSION['ep_flash']);

/* ---------- Data ---------- */
$classes = [];
$cr = pg_query($con, "SELECT id, class_name, value FROM school_classes ORDER BY value");
while ($cr && ($c = pg_fetch_assoc($cr))) $classes[] = ['id' => (int) $c['id'], 'name' => $c['class_name'], 'value' => $c['value']];

// Fee plan, for the admission form (only when the fee-detail columns exist)
$feeReady = ep_has_split($con);
$locations = $plans = $feeRows = [];
if ($feeReady) {
    $lr = @pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = TRUE ORDER BY name");
    foreach (($lr ? pg_fetch_all($lr) : []) ?: [] as $l) $locations[] = ['id' => (int) $l['id'], 'name' => $l['name']];
    $pr = @pg_query($con, "SELECT name, string_agg(DISTINCT division, ', ') AS division FROM plans WHERE is_active = TRUE GROUP BY name ORDER BY name");
    if (!$pr) $pr = @pg_query($con, "SELECT DISTINCT student_type AS name, NULL AS division FROM fee_structure ORDER BY 1");
    foreach (($pr ? pg_fetch_all($pr) : []) ?: [] as $pl) $plans[] = ['name' => $pl['name'], 'division' => $pl['division']];
    $fr = @pg_query($con, "SELECT fs.class, fs.student_type AS plan, fs.location_id, fs.amount, fs.effective_from::text AS ef,
                                  COALESCE(fs.effective_until::text, '9999-12-31') AS eu, fc.category_name AS cat
                           FROM fee_structure fs JOIN fee_categories fc ON fc.id = fs.category_id
                           WHERE COALESCE(fc.category_type, 'structured') = 'structured' ORDER BY fc.id");
    foreach (($fr ? pg_fetch_all($fr) : []) ?: [] as $f) $feeRows[] = [$f['class'], $f['plan'], $f['location_id'] !== null ? (int) $f['location_id'] : null, (float) $f['amount'], $f['ef'], $f['eu'], $f['cat']];
}

$from = $ay . '-04-01';
$to = ($ay + 1) . '-04-01';
$r = pg_query_params($con, "
    SELECT pa.*, sc.class_name, sc.value AS class_value,
           creator.fullname AS created_by_name, closer.fullname AS closed_by_name
    FROM parent_admissions pa
    LEFT JOIN school_classes sc ON sc.id = pa.class_id
    LEFT JOIN rssimyaccount_members creator ON creator.associatenumber = pa.created_by
    LEFT JOIN rssimyaccount_members closer ON closer.associatenumber = pa.closed_by
    WHERE pa.created_at >= $1 AND pa.created_at < $2
    ORDER BY pa.created_at DESC", [$from, $to]);
$records = [];
$st = ['active' => 0, 'admin' => 0, 'archive' => 0, 'admissions' => 0, 'enquiries' => 0, 'paid' => 0.0, 'due' => 0.0, 'mine' => 0];
foreach (($r ? pg_fetch_all($r) : []) ?: [] as $x) {
    $state = $x['is_closed'] === 't' ? 'archive' : ($x['system_process_completed'] === 't' ? 'admin' : 'active');
    $adm = $x['visit_type'] === 'taking admission';
    $st[$state]++;
    $st[$adm ? 'admissions' : 'enquiries']++;
    if ($adm) {
        $st['paid'] += (float) $x['deposited_amount'];
        $st['due'] += (float) $x['due_amount'];
    }
    if ($x['created_by'] === $user_id && $state === 'active') $st['mine']++;
    $records[] = [
        'id' => (int) $x['id'], 'ref' => build_ref_number($x['id'], $x['created_at']), 'state' => $state,
        'name' => $x['name'], 'mobile' => $x['mobile'], 'dob' => $x['date_of_birth'], 'class_id' => $x['class_id'] !== null ? (int) $x['class_id'] : null,
        'class' => $x['class_name'] ? $x['class_name'] : '', 'visit' => $x['visit_type'], 'school' => $x['previous_school'],
        'address' => $x['current_address'], 'aadhar_by' => $x['aadhar_submitted_by'], 'aadhar' => $x['aadhar_number'], 'remarks' => $x['remarks'],
        'family' => $x['family_member_count'], 'income' => $x['monthly_income'], 'fee_date' => $x['fees_submission_date'],
        'total' => $x['total_fee'], 'paid' => $x['deposited_amount'], 'due' => $x['due_amount'], 'fee_month' => $x['fees_month'],
        'mode' => $x['payment_mode'], 'txn' => $x['transaction_id'],
        'cash' => $x['cash_amount'] ?? null, 'online' => $x['online_amount'] ?? null,
        'location_id' => isset($x['location_id']) ? (int) $x['location_id'] : null, 'plan' => $x['plan'] ?? null,
        'gross' => $x['gross_fee'] ?? null, 'disc_type' => $x['discount_type'] ?? null, 'disc_value' => $x['discount_value'] ?? null,
        'by' => $x['created_by'], 'by_name' => $x['created_by_name'] ?: $x['created_by'], 'at' => $x['created_at'],
        'updated' => $x['updated_at'] ?? null,
        'closed_by' => $x['closed_by_name'] ?: $x['closed_by'], 'closed_at' => $x['closed_at'], 'close_remarks' => $x['close_remarks'],
        'mine' => $x['created_by'] === $user_id,
    ];
}
// Admin check (student list + fee portal) and "enquiries that joined"
[$checks, $studentsByMobile] = ep_system_check($con, $records);
$st['exact'] = 0;
$st['review'] = 0;
foreach ($records as &$rec) {
    $rec['check'] = $isAdmin ? ($checks[$rec['id']] ?? null) : null;
    if ($rec['check'] && in_array($rec['check']['status'], ['exact', 'na'], true)) $st['exact']++;
    elseif ($rec['check']) $st['review']++;
}
unset($rec);

$admissionsByMobile = [];
foreach ($records as $rec) if ($rec['visit'] === 'taking admission') $admissionsByMobile[ep_mobile10($rec['mobile'])][] = $rec;
$st['joined'] = 0;
foreach ($records as &$rec) {
    $rec['joined'] = false;
    if ($rec['visit'] !== 'inquiry') continue;
    $m = ep_mobile10($rec['mobile']);
    $day = substr((string) $rec['at'], 0, 10);
    // same mobile and the same (or nearly the same) child's name, admitted after the enquiry
    foreach ($admissionsByMobile[$m] ?? [] as $a) if ($a['at'] >= $rec['at'] && ep_name_score($a['name'], $rec['name']) > 0) $rec['joined'] = true;
    foreach ($studentsByMobile[$m] ?? [] as $s) if ($s['doa'] && $s['doa'] >= $day && ep_name_score($s['studentname'], $rec['name']) > 0) $rec['joined'] = true;
    if ($rec['joined']) $st['joined']++;
}
unset($rec);

// This month, and the class most asked for
$monthStart = date('Y-m-01');
$st['month'] = count(array_filter($records, fn($x) => substr((string) $x['at'], 0, 10) >= $monthStart));
$byClass = [];
foreach ($records as $rec) if ($rec['class']) $byClass[$rec['class']] = ($byClass[$rec['class']] ?? 0) + 1;
arsort($byClass);
$topClass = $byClass ? array_key_first($byClass) : null;

$years = [];
for ($i = 0; $i < 5; $i++) $years[$current_ay - $i] = ($current_ay - $i) . '–' . substr((string) ($current_ay - $i + 1), 2);
if (!$isAdmin && $tabParam === 'admin') $tabParam = 'active';
$rupee = fn($n) => '₹' . number_format((float) $n, 0);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .ep-tabs { display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid var(--rm-line); margin-bottom: 14px; }
        .ep-tab { border: 0; background: none; padding: 8px 14px; font-weight: 600; color: var(--rm-sub); border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .ep-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .ep-tab b { display: inline-block; min-width: 22px; padding: 0 6px; margin-left: 6px; border-radius: 999px; background: #eef1f6; color: var(--rm-ink); font-size: .76rem; }
        .ep-tab.on b { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ep-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
        .ep-bar .form-control { flex: 1 1 220px; max-width: 320px; }
        .ep-bar .form-select { width: auto; }
        .ep-sel { display: none; align-items: center; gap: 8px; flex-wrap: wrap; background: var(--rm-brand-soft); border: 1px solid #cfdcf8; border-radius: 10px; padding: 6px 10px; margin-bottom: 10px; font-size: .88rem; }
        .ep-sel.on { display: flex; }
        .ep-sub { display: block; color: var(--rm-sub); font-size: .8rem; }
        .ep-ref { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; background: #f3f6fb; border: 1px dashed #cdd8ea; color: #2a4a80; padding: 0 6px; border-radius: 4px; cursor: copy; white-space: nowrap; }
        .ep-row { cursor: pointer; }
        .ep-due { color: #b42318; font-weight: 600; }
        #epForm, #epView { width: min(640px, 100vw); }
        #epForm .offcanvas-body { padding-bottom: 16px; }
        .ep-sec { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); margin: 18px 0 8px; font-weight: 600; }
        .ep-box { background: #f7f9fc; border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px; }
        .ep-foot { position: sticky; bottom: -16px; z-index: 5; margin: 20px -16px -16px; background: #fff; border-top: 1px solid var(--rm-line); padding: 12px 16px; display: flex; gap: 8px; align-items: center; box-shadow: 0 -6px 12px -10px rgba(20, 40, 80, .25); }
        .ep-seg { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .ep-seg label { border: 1px solid var(--rm-line); border-radius: 12px; padding: 10px 12px; cursor: pointer; background: #fff; }
        .ep-seg label b { display: block; }
        .ep-seg label span { font-size: .8rem; color: var(--rm-sub); }
        .ep-seg input:checked + label { border-color: var(--rm-brand); background: var(--rm-brand-soft); box-shadow: 0 0 0 1px var(--rm-brand) inset; }
        .ep-dup { font-size: .82rem; background: var(--rm-warn-soft, #fff7e8); border: 1px solid #f3d3a5; color: #7a4f0c; border-radius: 8px; padding: 6px 10px; margin-top: 6px; }
        .ep-dl { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px 18px; font-size: .9rem; }
        .ep-dl div span { display: block; color: var(--rm-sub); font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; }
        .ep-flow { display: flex; align-items: center; gap: 6px; font-size: .78rem; color: var(--rm-sub); margin: 4px 0 14px; }
        .ep-flow span { display: flex; align-items: center; gap: 5px; }
        .ep-flow i.d { width: 10px; height: 10px; border-radius: 50%; background: #dfe4ec; display: inline-block; }
        .ep-flow span.on { color: var(--rm-ink); font-weight: 600; }
        .ep-flow span.on i.d, .ep-flow span.done i.d { background: var(--rm-brand); }
        .ep-flow em { flex: 0 0 22px; height: 2px; background: #dfe4ec; }
        .ep-flow em.done { background: var(--rm-brand); }
        .ep-kid { margin-bottom: 10px; }
        .ep-kid-h { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; font-weight: 600; font-size: .9rem; }
        .ep-chk { display: inline-flex; align-items: center; gap: 4px; border-radius: 999px; padding: 1px 9px; font-size: .76rem; font-weight: 600; white-space: nowrap; }
        .ep-chk.exact { background: var(--rm-ok-soft, #e8f6ee); color: #1e7b4a; }
        .ep-chk.review { background: var(--rm-warn-soft, #fff7e8); color: #8a5a10; }
        .ep-chk.missing { background: var(--rm-bad-soft, #fdeeee); color: #a12b2b; }
        .ep-chk.na { background: #eef1f6; color: var(--rm-sub); }
        .ep-check-box { border-radius: 12px; padding: 12px; border: 1px solid var(--rm-line); }
        .ep-check-box.exact { border-color: #bfe3cc; background: #f3fbf6; }
        .ep-check-box.review { border-color: #f3d3a5; background: #fffaf0; }
        .ep-check-box.missing { border-color: #f1c4c4; background: #fff6f6; }
        /* family total: one card with a progress bar */
        .ep-sum { border-radius: 14px; padding: 14px 16px; background: #fff; border: 1px solid var(--rm-line, #e5e9f0); }
        .ep-sum-l { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 600; }
        .ep-sum-row { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; margin-top: 4px; }
        .ep-sum-row .v { font-size: 1.35rem; font-weight: 600; line-height: 1.15; letter-spacing: -.01em; color: var(--rm-ink, #1f2937); }
        .ep-sum-row .v.ok { font-size: 1rem; color: #3d7a5a; }
        .ep-sum-l::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-right: 6px; vertical-align: 1px; background: #8fcaa8; }
        .ep-sum-row .end .ep-sum-l::before { background: #e8b48f; }
        .ep-sum-row .end { text-align: right; }
        .ep-prog { height: 6px; border-radius: 99px; background: #eef1f5; overflow: hidden; margin: 10px 0 6px; }
        .ep-prog i { display: block; height: 100%; border-radius: 99px; background: #8fcaa8; transition: width .3s ease; }
        .ep-sum-f { font-size: .8rem; color: var(--rm-sub); }
        /* cash / online split */
        .ep-split { border: 1px solid var(--rm-line, #e5e9f0); border-radius: 14px; padding: 12px 14px; background: #fff; }
        .ep-split-h { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 8px; }
        .ep-split-h b { font-size: .9rem; }
        .ep-split-st { font-size: .76rem; font-weight: 600; border-radius: 999px; padding: 2px 10px; white-space: nowrap; }
        .ep-split-st.ok { background: #e8f6ee; color: #1a7f4b; }
        .ep-split-st.bad { background: #fdeeee; color: #a12b2b; }
        .ep-split .input-group-text { background: #f6f8fb; color: var(--rm-sub); }
        .ep-sbar { display: flex; height: 6px; border-radius: 99px; overflow: hidden; background: #e6ebf2; margin-top: 10px; }
        .ep-sbar i { display: block; height: 100%; transition: width .3s ease; }
        .ep-sbar .c { background: #f0cf9c; }
        .ep-sbar .o { background: #aebff0; }
        .ep-sleg { display: flex; justify-content: space-between; font-size: .76rem; color: var(--rm-sub); margin-top: 4px; }
        .ep-sleg span::before { content: ''; display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; vertical-align: 0; }
        .ep-sleg .c::before { background: #f0cf9c; }
        .ep-sleg .o::before { background: #aebff0; }
        .ep-joined { font-size: .72rem; color: #1e7b4a; white-space: nowrap; }
        .ep-chkcol { display: none; }
        .ep-tab-admin .ep-chkcol { display: table-cell; }
        .req::after { content: ' *'; color: #c0392b; }
        /* after Save: mark only what is missing or wrong, not every field that is fine */
        .was-validated .form-control:valid, .was-validated .form-select:valid { border-color: var(--rm-line, #dee2e6); background-image: none; padding-right: .75rem; box-shadow: none; }
        .was-validated .form-select:valid { background-image: var(--bs-form-select-bg-img); padding-right: 2.25rem; }
        .was-validated .form-control:valid:focus, .was-validated .form-select:valid:focus { border-color: #86b7fe; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .15); }
        @media (max-width: 575px) { .ep-dl { grid-template-columns: 1fr; } }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($flash): ?>
                <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-chat-left-text"></i><div class="k">Visits this year</div><div class="v"><?= $st['enquiries'] + $st['admissions'] ?></div><div class="n"><?= $st['enquiries'] ?> enquiries · <?= $st['admissions'] ?> admissions · <?= $st['month'] ?> this month</div></div>
                <div class="rm-stat"><i class="bi bi-arrow-right-circle"></i><div class="k">Enquiries that joined</div><div class="v"><?= $st['joined'] ?><small class="fs-6 text-muted"> / <?= $st['enquiries'] ?></small></div><div class="n"><?= $st['enquiries'] ? round($st['joined'] * 100 / $st['enquiries']) . '% took admission later' : 'No enquiries yet' ?><?= $topClass ? ' · most asked: ' . $h($topClass) : '' ?></div></div>
                <div class="rm-stat <?= $st['mine'] ? 'hl' : '' ?>"><i class="bi bi-pencil-square"></i><div class="k">Active</div><div class="v"><?= $st['active'] ?></div><div class="n"><?= $st['mine'] ? $st['mine'] . ' added by you, to complete' : 'Nothing waiting on you' ?></div></div>
                <div class="rm-stat <?= $isAdmin && $st['admin'] ? 'hl' : '' ?>"><i class="bi bi-person-check"></i><div class="k">Admin workflow</div><div class="v"><?= $st['admin'] ?></div><div class="n"><?= $isAdmin && $st['admin'] ? $st['exact'] . ' ready to close · ' . $st['review'] . ' to review' : $st['archive'] . ' closed' ?></div></div>
            </div>

            <div class="card">
                <div class="card-body pt-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="ep-tabs flex-grow-1" id="tabs" role="tablist">
                            <button type="button" class="ep-tab" data-tab="active">Active<b><?= $st['active'] ?></b></button>
                            <?php if ($isAdmin): ?><button type="button" class="ep-tab" data-tab="admin">Admin workflow<b><?= $st['admin'] ?></b></button><?php endif; ?>
                            <button type="button" class="ep-tab" data-tab="archive">Closed<b><?= $st['archive'] ?></b></button>
                        </div>
                        <div class="d-flex gap-2 mb-2">
                            <select class="form-select" id="ay" aria-label="Academic year" style="width:auto">
                                <?php foreach ($years as $y => $label): ?><option value="<?= $y ?>" <?= $y === $ay ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                            </select>
                            <button type="button" class="btn btn-primary text-nowrap" id="btnNew"><i class="bi bi-plus-lg"></i> New visit</button>
                        </div>
                    </div>

                    <div class="ep-bar">
                        <input type="search" class="form-control" id="q" placeholder="Search name, mobile or reference no." autocomplete="off">
                        <select class="form-select" id="fVisit" aria-label="Visit type">
                            <option value="">Enquiries and admissions</option>
                            <option value="inquiry">Enquiries only</option>
                            <option value="taking admission">Admissions only</option>
                        </select>
                        <select class="form-select" id="fClass" aria-label="Class">
                            <option value="">All classes</option>
                            <?php foreach ($classes as $c): ?><option value="<?= $c['id'] ?>"><?= $h($c['name']) ?></option><?php endforeach; ?>
                        </select>
                        <?php if ($isAdmin): ?>
                            <select class="form-select" id="fCheck" aria-label="System check" hidden>
                                <option value="">Any check result</option>
                                <option value="ready">Ready to close</option>
                                <option value="review">Review needed</option>
                                <option value="missing">Not found in student list</option>
                            </select>
                        <?php endif; ?>
                        <select class="form-select" id="fWho" aria-label="Added by">
                            <option value="">Added by anyone</option>
                            <option value="me">Added by me</option>
                        </select>
                        <button type="button" class="btn btn-light ms-auto" id="btnCsv"><i class="bi bi-download"></i> CSV</button>
                    </div>

                    <form method="post" id="bulkForm" class="ep-sel">
                        <input type="hidden" name="academic_year" value="<?= $ay ?>">
                        <input type="hidden" name="tab" id="bulkTab">
                        <input type="hidden" name="close_remarks" id="bulkRemarks">
                        <b id="selCount">0 selected</b>
                        <span id="bulkIds"></span>
                        <button type="submit" name="bulk_mark_completed" class="btn btn-sm btn-success" data-for="active"><i class="bi bi-check2-circle"></i> Mark completed</button>
                        <?php if ($isAdmin): ?>
                            <button type="submit" name="bulk_move_to_active" class="btn btn-sm btn-light" data-for="admin"><i class="bi bi-arrow-counterclockwise"></i> Back to Active</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-for="admin" id="bulkCloseBtn"><i class="bi bi-archive"></i> Close</button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-link" id="selClear">Clear</button>
                    </form>

                    <?php if ($isAdmin): ?>
                        <div class="ep-readybar small text-muted mb-2" id="readyBar" hidden>
                            <i class="bi bi-shield-check"></i> Each admission is checked against the student list (mobile, name, date of birth) and the fee portal (amount or transaction ID).
                            <button type="button" class="btn btn-sm btn-outline-success ms-2" id="selReady"><i class="bi bi-check2-all"></i> Select all ready to close</button>
                        </div>
                    <?php endif; ?>
                    <div id="grid"></div>
                </div>
            </div>
        </section>
    </main>

    <!-- New / edit -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="epForm" aria-labelledby="fTitle">
        <div class="offcanvas-header border-bottom">
            <div>
                <h5 class="offcanvas-title" id="fTitle">New visit</h5>
                <div class="small text-muted" id="fSub">Record a parent's enquiry or a new admission.</div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body position-relative">
            <form method="post" id="recForm" novalidate autocomplete="off">
                <input type="hidden" name="academic_year" value="<?= $ay ?>">
                <input type="hidden" name="tab" value="active">
                <input type="hidden" name="record_id" id="f_id">

                <div class="ep-seg">
                    <input type="radio" class="btn-check" name="visit_type" id="vt_inq" value="inquiry" required>
                    <label for="vt_inq"><b><i class="bi bi-chat-left-text"></i> Enquiry</b><span>The family came to ask about the school</span></label>
                    <input type="radio" class="btn-check" name="visit_type" id="vt_adm" value="taking admission">
                    <label for="vt_adm"><b><i class="bi bi-person-plus"></i> Admission</b><span>Taking admission today, with fee details</span></label>
                </div>

                <div class="ep-sec">Family</div>
                <div class="row g-2">
                    <div class="col-sm-5">
                        <label class="form-label req" for="f_mobile">Mobile</label>
                        <input type="tel" class="form-control" id="f_mobile" name="mobile" inputmode="numeric" maxlength="14" pattern="(\+?91[\s-]?)?0?\d{10}" required placeholder="10-digit number">
                        <div id="dupHint"></div>
                    </div>
                    <div class="col-sm-7">
                        <label class="form-label" for="f_address">Address</label>
                        <input type="text" class="form-control" id="f_address" name="current_address" maxlength="400">
                    </div>
                    <?php if ($feeReady): ?>
                        <div class="col-12 adm-only" hidden>
                            <label class="form-label req" for="f_loc">Centre</label>
                            <select class="form-select" id="f_loc" name="location_id">
                                <option value="">Choose the centre the child is joining</option>
                                <?php foreach ($locations as $l): ?><option value="<?= $l['id'] ?>"><?= $h($l['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="col-6 adm-only" hidden>
                        <label class="form-label req" for="f_family">Family members</label>
                        <input type="number" class="form-control" id="f_family" name="family_member_count" min="1" max="50">
                    </div>
                    <div class="col-6 adm-only" hidden>
                        <label class="form-label req" for="f_income">Monthly income (₹)</label>
                        <input type="number" class="form-control" id="f_income" name="monthly_income" min="0" step="1">
                    </div>
                </div>

                <div class="ep-sec" id="kidsTitle">Child</div>
                <div id="kids"></div>
                <button type="button" class="btn btn-light btn-sm w-100" id="addKid"><i class="bi bi-plus-lg"></i> Add another child from this family</button>
                <div class="form-text" id="kidsHint" hidden>Each child is saved as a separate record with their own reference number. The family details above are used for all of them.</div>
                <div id="feeSum" class="mt-2"></div>

                <div class="adm-only" hidden>
                    <div class="ep-sec">Fee payment</div>
                    <div class="ep-box">
                        <div class="row g-2">
                            <div class="col-6 col-sm-4">
                                <label class="form-label req" for="f_fdate">Paid on</label>
                                <input type="date" class="form-control" id="f_fdate" name="fees_submission_date" max="<?= date('Y-m-d') ?>">
                            </div>
                            <div class="col-6 col-sm-4">
                                <label class="form-label req" for="f_fmonth">Fee for month</label>
                                <input type="month" class="form-control" id="f_fmonth" name="fees_month">
                            </div>
                            <div class="col-12 col-sm-4">
                                <label class="form-label req" for="f_mode">Paid by</label>
                                <select class="form-select" id="f_mode" name="payment_mode">
                                    <option value="">Choose</option>
                                    <option value="cash">Cash</option>
                                    <option value="online">Online</option>
                                    <?php if (ep_has_split($con)): ?><option value="both">Part cash, part online</option><?php endif; ?>
                                </select>
                                <div class="form-text" id="modeHint" hidden>Nothing paid now.</div>
                            </div>
                            <div class="col-12" id="txnBox" hidden>
                                <label class="form-label req" for="f_txn">Transaction ID <span class="text-muted small" id="txnNote"></span></label>
                                <input type="text" class="form-control" id="f_txn" name="transaction_id" maxlength="100">
                            </div>
                            <div class="col-12" id="splitBox" hidden>
                                <div class="ep-split">
                                    <div class="ep-split-h"><b id="splitTitle">How was it paid?</b><span class="ep-split-st" id="splitWarn" hidden></span></div>
                                    <div class="row g-2">
                                        <div class="col-6"><label class="form-label req" for="f_cash">Cash</label><div class="input-group"><span class="input-group-text">₹</span><input type="number" class="form-control" id="f_cash" name="cash_amount" min="1" step="0.01" inputmode="decimal"></div></div>
                                        <div class="col-6"><label class="form-label req" for="f_online">Online</label><div class="input-group"><span class="input-group-text">₹</span><input type="number" class="form-control" id="f_online" name="online_amount" min="1" step="0.01" inputmode="decimal"></div></div>
                                    </div>
                                    <div class="ep-sbar"><i class="c" id="sbarC" style="width:50%"></i><i class="o" id="sbarO" style="width:50%"></i></div>
                                    <div class="ep-sleg"><span class="c" id="slegC">Cash</span><span class="o" id="slegO">Online</span></div>
                                    <div class="form-text mt-1">Change either box and the other one adjusts. The fee processor records it per child in the fee portal.</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="ep-sec">Notes</div>
                <textarea class="form-control" id="f_remarks" name="remarks" rows="3" maxlength="1000" placeholder="Anything the next person should know"></textarea>

                <div class="ep-foot">
                    <button type="submit" class="btn btn-primary" id="fSave" name="submit_admission"><i class="bi bi-check2"></i> Save</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="offcanvas">Cancel</button>
                    <span class="small text-muted ms-auto" id="fNote"></span>
                </div>
            </form>
        </div>
    </div>

    <!-- View -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="epView" aria-labelledby="vTitle">
        <div class="offcanvas-header border-bottom">
            <div>
                <h5 class="offcanvas-title" id="vTitle"></h5>
                <div class="small text-muted" id="vSub"></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body" id="vBody"></div>
        <div class="border-top p-3 d-flex flex-wrap gap-2" id="vActs"></div>
    </div>

    <!-- Close -->
    <div class="modal fade" id="closeModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" id="closeForm">
                <input type="hidden" name="academic_year" value="<?= $ay ?>">
                <input type="hidden" name="tab" value="admin">
                <div id="closeIds"></div>
                <div class="modal-header">
                    <h5 class="modal-title" id="closeTitle">Close record</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning small py-2" id="closeWarn" hidden></div>
                    <p class="mb-2 small text-muted">Closed records move to the Closed tab and can no longer be changed.</p>
                    <label class="form-label" for="close_remarks">Remark (optional)</label>
                    <textarea class="form-control" id="close_remarks" name="close_remarks" rows="3" maxlength="500"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="bulk_close" class="btn btn-danger">Close</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Single-record actions -->
    <form method="post" id="actForm" hidden>
        <input type="hidden" name="academic_year" value="<?= $ay ?>">
        <input type="hidden" name="tab" id="actTab">
        <input type="hidden" name="record_id" id="actId">
        <input type="hidden" id="actName" value="1">
    </form>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/rm-grid.js"></script>
    <script>
        (function() {
            const REC = <?= json_encode($records, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
            const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
            const esc = RMGrid.esc, $ = id => document.getElementById(id);
            const fVisit = $('fVisit'), fClass = $('fClass'), fWho = $('fWho'), fCheck = $('fCheck');
            const CHECK = { exact: ['exact', 'bi-check2-circle', 'Ready to close'], na: ['na', 'bi-dash-circle', 'Enquiry, ready to close'], review: ['review', 'bi-exclamation-triangle', 'Review'], missing: ['missing', 'bi-x-circle', 'Not found'] };
            const ready = r => r.check && (r.check.status === 'exact' || r.check.status === 'na');
            const chkPill = r => r.check ? `<span class="ep-chk ${CHECK[r.check.status][0]}" title="${esc((r.check.reasons || []).join(' '))}"><i class="bi ${CHECK[r.check.status][1]}"></i> ${CHECK[r.check.status][2]}</span>` : '';
            let tab = <?= json_encode($tabParam) ?>;

            const d = s => s ? new Date(String(s).replace(' ', 'T')).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '';
            const dt = s => s ? new Date(String(s).replace(' ', 'T')).toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }) : '';
            const inr = n => n === null || n === undefined || n === '' ? '—' : '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
            const age = dob => { if (!dob) return ''; const b = new Date(dob), n = new Date(); let y = n.getFullYear() - b.getFullYear(); if (n < new Date(n.getFullYear(), b.getMonth(), b.getDate())) y--; return y >= 0 ? y : ''; };
            const famSize = r => REC.filter(x => x.mode === 'both' && x.mobile === r.mobile && x.fee_date === r.fee_date && x.txn === r.txn).length;
            const modeText = r => r.mode === 'both' ? `Part cash, part online (family paid cash ${inr(r.cash)} + online ${inr(r.online)}${famSize(r) > 1 ? ' for ' + famSize(r) + ' children' : ''})` : (r.mode ? r.mode[0].toUpperCase() + r.mode.slice(1) : '');
            const visitPill = r => r.visit === 'taking admission' ? '<span class="rm-pill ok">Admission</span>' : '<span class="rm-pill info">Enquiry</span>';
            const canSelect = r => (r.state === 'active' && r.mine) || (r.state === 'admin' && IS_ADMIN);
            const mask = a => a ? 'XXXX XXXX ' + String(a).slice(-4) : '';

            const grid = RMGrid({
                el: '#grid', rows: REC, key: 'id', select: true, search: '#q', pageSize: 25,
                empty: 'No records here.',
                text: r => [r.name, r.mobile, r.ref, r.class, r.by_name, r.school].join(' '),
                filter: r => r.state === tab && (!fVisit.value || r.visit === fVisit.value) && (!fClass.value || String(r.class_id) === fClass.value) && (!fWho.value || r.mine) &&
                    (tab !== 'admin' || !fCheck || !fCheck.value || (fCheck.value === 'ready' ? ready(r) : r.check && r.check.status === fCheck.value)),
                rowClass: () => 'ep-row',
                columns: [
                    { label: 'Child', sort: r => r.name, html: r => `<b>${esc(r.name)}</b><span class="ep-sub">${r.dob ? 'Age ' + age(r.dob) + ' · ' : ''}${esc(r.class || 'No class')}</span>`, cls: 'text-nowrap' },
                    { label: 'Mobile', html: r => `<a href="tel:${esc(r.mobile)}" data-stop>${esc(r.mobile)}</a>`, cls: 'text-nowrap' },
                    { label: 'Visit', sort: r => r.visit, html: r => visitPill(r) + (r.joined ? '<span class="ep-joined d-block"><i class="bi bi-arrow-right-circle"></i> Joined later</span>' : '') },
                    { label: 'System check', sort: r => r.check ? ['exact', 'na', 'review', 'missing'].indexOf(r.check.status) : 9, html: chkPill, cls: 'ep-chkcol', hcls: 'ep-chkcol' },
                    { label: 'Fee', sort: r => +r.due || 0, desc: true, html: r => r.visit === 'taking admission' ? `${inr(r.paid)}<span class="ep-sub">${+r.due > 0 ? '<span class="ep-due">' + inr(r.due) + ' due</span>' : 'Paid in full'}</span>` : '<span class="text-muted">—</span>', cls: 'text-nowrap' },
                    { label: 'Ref no.', html: r => `<span class="ep-ref" data-copy="${esc(r.ref)}" title="Click to copy">${esc(r.ref)}</span>` },
                    { label: 'Added', sort: r => r.at, desc: true, html: r => `${esc(d(r.at))}<span class="ep-sub">${r.mine ? 'by you' : esc(r.by_name)}</span>`, cls: 'text-nowrap' },
                    { label: '', html: r => (r.state === 'active' && r.mine ? `<button type="button" class="btn btn-sm btn-light" data-edit="${r.id}" title="Edit"><i class="bi bi-pencil"></i></button> ` : '') + `<button type="button" class="btn btn-sm btn-outline-primary">Open</button>`, cls: 'text-end text-nowrap' }
                ],
                onChange: g => {
                    // only records this person can act on stay selected
                    [...g.selected].forEach(k => { if (!canSelect(g.row(k))) g.selected.delete(k); });
                    const n = g.selected.size;
                    $('bulkForm').classList.toggle('on', n > 0);
                    $('selCount').textContent = n + ' selected';
                    $('bulkIds').innerHTML = [...g.selected].map(k => `<input type="hidden" name="record_ids[]" value="${esc(k)}">`).join('');
                    document.querySelectorAll('#bulkForm [data-for]').forEach(b => b.hidden = b.dataset.for !== tab);
                    document.querySelectorAll('#grid tbody tr').forEach(tr => {
                        const r = g.row(tr.dataset.key), cb = tr.querySelector('[data-row]');
                        if (cb && r && !canSelect(r)) { cb.disabled = true; cb.title = r.state === 'archive' ? 'Closed' : 'Only the person who added it can do this'; }
                    });
                }
            });

            function setTab(t, push) {
                tab = t;
                document.querySelectorAll('.ep-tab').forEach(b => b.classList.toggle('on', b.dataset.tab === t));
                $('bulkTab').value = t;
                grid.clearSelection();
                grid.refresh();
                if (push) { const u = new URL(location.href); u.searchParams.set('tab', t); history.replaceState(null, '', u); }
                // no checkboxes in Closed; nothing selectable for others' Active records
                document.getElementById('grid').classList.toggle('ep-nosel', t === 'archive');
                document.getElementById('grid').classList.toggle('ep-tab-admin', t === 'admin');
                if (fCheck) { fCheck.hidden = t !== 'admin'; $('readyBar').hidden = t !== 'admin' || !REC.some(r => r.state === 'admin'); }
            }
            $('tabs').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) setTab(b.dataset.tab, true); });
            [fVisit, fClass, fWho, fCheck].filter(Boolean).forEach(el => el.addEventListener('change', () => grid.refresh()));
            $('selReady')?.addEventListener('click', () => {
                grid.selected.clear();
                grid.visible().filter(ready).forEach(r => grid.selected.add(String(r.id)));
                grid.refresh(true);
                if (!grid.selected.size) alert('No records in this list are ready to close.');
            });
            $('ay').addEventListener('change', function() { location.href = '?academic_year=' + this.value + '&tab=' + tab; });
            $('selClear').addEventListener('click', () => grid.clearSelection());
            $('bulkForm').addEventListener('submit', e => {
                const n = grid.selected.size, b = e.submitter;
                const msg = b && b.name === 'bulk_mark_completed' ? `Send ${n} record${n === 1 ? '' : 's'} to Admin workflow?` : `Move ${n} record${n === 1 ? '' : 's'} back to Active?`;
                if (!confirm(msg)) e.preventDefault();
            });
            const st = document.createElement('style');
            st.textContent = '.ep-nosel .rmg-chk{display:none}';
            document.head.appendChild(st);

            document.getElementById('grid').addEventListener('click', e => {
                const cp = e.target.closest('[data-copy]');
                if (cp) { navigator.clipboard?.writeText(cp.dataset.copy); cp.textContent = 'Copied'; setTimeout(() => cp.textContent = cp.dataset.copy, 900); return; }
                if (e.target.closest('[data-stop]') || e.target.closest('.rmg-chk')) return;
                const ed = e.target.closest('[data-edit]');
                if (ed) { openForm(grid.row(ed.dataset.edit)); return; }
                const tr = e.target.closest('tr[data-key]');
                if (tr) openView(grid.row(tr.dataset.key));
            });

            $('btnCsv').addEventListener('click', () => {
                const cell = v => { v = String(v ?? ''); if (/^[=+@-]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
                const lines = [['Ref no', 'Name', 'Date of birth', 'Class', 'Mobile', 'Visit', 'School', 'Address', 'Family members', 'Monthly income', 'Total fee', 'Paid', 'Due', 'Paid on', 'Fee month', 'Paid by', 'Cash', 'Online', 'Transaction ID', 'Centre', 'Plan', 'Fee before discount', 'Discount', 'Remarks', 'Status', 'Added by', 'Added on', 'Closed by', 'Closed on', 'Close remark']];
                grid.visible().forEach(r => lines.push([r.ref, r.name, r.dob, r.class, r.mobile, r.visit === 'inquiry' ? 'Enquiry' : 'Admission', r.school, r.address, r.family, r.income, r.total, r.paid, r.due, r.fee_date, r.fee_month, modeText(r), r.cash, r.online, r.txn, (LOCS.find(l => l.id === r.location_id) || {}).name || '', r.plan || '', r.gross ?? '', r.disc_value ? (r.disc_type === 'percent' ? r.disc_value + '%' : r.disc_value) : '', r.remarks,
                    { active: 'Active', admin: 'Admin workflow', archive: 'Closed' }[r.state], r.by_name, r.at, r.closed_by, r.closed_at, r.close_remarks]));
                const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(new Blob(['\uFEFF' + lines.map(x => x.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8;' })), download: 'enquiries_' + tab + '_' + new Date().toISOString().slice(0, 10) + '.csv' });
                document.body.appendChild(a); a.click(); a.remove();
            });

            /* ---------- view ---------- */
            const view = new bootstrap.Offcanvas($('epView'));
            function openView(r) {
                $('vTitle').textContent = r.name;
                $('vSub').innerHTML = `Ref no. <span class="ep-ref" data-copy="${esc(r.ref)}">${esc(r.ref)}</span> · ${visitPill(r)}`;
                const lvl = { active: 1, admin: 2, archive: 3 }[r.state];
                const flow = `<div class="ep-flow">
                    <span class="${lvl === 1 ? 'on' : 'done'}"><i class="d"></i>Active</span><em class="${lvl > 1 ? 'done' : ''}"></em>
                    <span class="${lvl === 2 ? 'on' : lvl > 2 ? 'done' : ''}"><i class="d"></i>Admin workflow</span><em class="${lvl > 2 ? 'done' : ''}"></em>
                    <span class="${lvl === 3 ? 'on' : ''}"><i class="d"></i>Closed</span></div>`;
                const f = (k, v) => `<div><span>${k}</span>${v === '' || v === null || v === undefined ? '<span class="text-muted" style="text-transform:none;font-size:.9rem">—</span>' : v}</div>`;
                let h = flow + '<div class="ep-dl">' +
                    f('Date of birth', r.dob ? esc(d(r.dob)) + ' (age ' + age(r.dob) + ')' : '') + f('Class', esc(r.class)) +
                    f('Mobile', r.mobile ? `<a href="tel:${esc(r.mobile)}">${esc(r.mobile)}</a>` : '') + f('School', esc(r.school)) +
                    f('Address', esc(r.address)) + f('Aadhaar', r.aadhar ? esc(r.aadhar) + (r.aadhar_by ? ' <span class="text-muted">(' + esc(r.aadhar_by === 'self' ? 'child' : r.aadhar_by) + ')</span>' : '') : (r.aadhar_by ? 'Submitted (' + esc(r.aadhar_by) + ')' : '')) +
                    '</div>';
                if (r.visit === 'taking admission') {
                    h += '<div class="ep-sec">Admission and fee</div><div class="ep-box ep-dl">' +
                        f('Family members', esc(r.family)) + f('Monthly income', inr(r.income)) +
                        (r.plan || r.location_id ? f('Centre / plan', esc((LOCS.find(l => l.id === r.location_id) || {}).name || '—') + ' · ' + esc(r.plan || '—')) : '') +
                        (+r.disc_value > 0 ? f('Fee before discount', inr(r.gross) + ' · discount ' + (r.disc_type === 'percent' ? esc(+r.disc_value) + '%' : inr(r.disc_value))) : '') +
                        f('Total fee', inr(r.total)) + f('Paid', inr(r.paid) + (+r.due > 0 ? ` · <span class="ep-due">${inr(r.due)} due</span>` : '')) +
                        f('Paid on', esc(d(r.fee_date))) + f('Fee month', r.fee_month ? esc(new Date(r.fee_month + '-01').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })) : '') +
                        f('Paid by', esc(modeText(r))) + f('Transaction ID', esc(r.txn)) + '</div>';
                }
                if (r.check && r.state === 'admin') {
                    const c = r.check, cs = CHECK[c.status];
                    h += `<div class="ep-sec">System check</div><div class="ep-check-box ${cs[0]}"><div class="mb-1">${chkPill(r)}</div>` +
                        (c.reasons || []).map(x => `<div class="small">• ${esc(x)}</div>`).join('');
                    if (c.student) h += `<div class="ep-dl mt-2">${f('Student', esc(c.student.id) + ' · ' + esc(c.student.name))}${f('Class / admitted', esc(c.student.class || '-') + (c.student.doa ? ' · ' + esc(d(c.student.doa)) : ''))}</div>`;
                    if (c.payments && c.payments.length) h += `<div class="small mt-2"><b>Fee portal payments near the fee date</b>${c.payments.map(p => `<div>${inr(p.amount)} on ${esc(d(p.date))}${p.month ? ' · ' + esc(p.month) : ''}${p.txn ? ' · ' + esc(p.txn) : ''}</div>`).join('')}</div>`;
                    h += '</div>';
                }
                const sibs = REC.filter(x => x.id !== r.id && x.mobile && r.mobile && x.mobile.slice(-10) === r.mobile.slice(-10));
                if (sibs.length) h += `<div class="ep-sec">Same mobile this year</div>` + sibs.map(x => `<div class="small"><a href="#" data-open="${x.id}">${esc(x.name)}</a> · ${x.visit === 'inquiry' ? 'Enquiry' : 'Admission'} · ${esc(d(x.at))} · ${esc({ active: 'Active', admin: 'Admin workflow', archive: 'Closed' }[x.state])}</div>`).join('');
                if (r.remarks) h += `<div class="ep-sec">Notes</div><div style="white-space:pre-line">${esc(r.remarks)}</div>`;
                h += `<div class="ep-sec">History</div><div class="small">Added by ${esc(r.by_name)} on ${esc(dt(r.at))}${r.updated ? '<br>Last edited ' + esc(dt(r.updated)) : ''}` +
                    (r.state === 'archive' ? `<br>Closed by ${esc(r.closed_by || '')} on ${esc(dt(r.closed_at))}${r.close_remarks ? ': “' + esc(r.close_remarks) + '”' : ''}` : '') + '</div>';
                $('vBody').innerHTML = h;
                let a = '';
                if (r.state === 'active' && r.mine) a += `<button type="button" class="btn btn-light" data-act="edit"><i class="bi bi-pencil"></i> Edit</button><button type="button" class="btn btn-success" data-act="mark_completed"><i class="bi bi-check2-circle"></i> Mark completed</button>`;
                if (r.state === 'admin' && IS_ADMIN) a += `<button type="button" class="btn btn-light" data-act="move_to_active"><i class="bi bi-arrow-counterclockwise"></i> Back to Active</button><button type="button" class="btn btn-outline-danger" data-act="close"><i class="bi bi-archive"></i> Close</button>`;
                if (r.state === 'active' && !r.mine) a += `<span class="small text-muted">Only ${esc(r.by_name)} can edit or complete this record.</span>`;
                $('vActs').innerHTML = a;
                $('vActs').hidden = !a;
                $('vActs').dataset.id = r.id;
                view.show();
            }
            $('epView').addEventListener('click', e => {
                const op = e.target.closest('[data-open]');
                if (op) { e.preventDefault(); openView(grid.row(op.dataset.open)); return; }
                const cp = e.target.closest('[data-copy]');
                if (cp) { navigator.clipboard?.writeText(cp.dataset.copy); cp.textContent = 'Copied'; setTimeout(() => cp.textContent = cp.dataset.copy, 900); }
                const b = e.target.closest('[data-act]');
                if (!b) return;
                const r = grid.row($('vActs').dataset.id);
                if (b.dataset.act === 'edit') { view.hide(); openForm(r); return; }
                if (b.dataset.act === 'close') { view.hide(); askClose([r.id], r.name); return; }
                if (b.dataset.act === 'mark_completed' && !confirm('Send ' + r.name + ' to Admin workflow? You will not be able to edit it after this.')) return;
                $('actId').value = r.id;
                $('actTab').value = tab;
                $('actName').name = b.dataset.act;
                b.disabled = true;
                $('actForm').submit();
            });

            /* ---------- close ---------- */
            const closeModal = new bootstrap.Modal($('closeModal'));
            function askClose(ids, name) {
                const notReady = ids.map(i => grid.row(i)).filter(r => r && r.check && !ready(r)).length;
                $('closeWarn').hidden = !notReady;
                $('closeWarn').textContent = notReady ? `${notReady} of these ${notReady === 1 ? 'is' : 'are'} not a full match in the student list or fee portal. Close only if you have checked ${notReady === 1 ? 'it' : 'them'}.` : '';
                $('closeIds').innerHTML = ids.map(i => `<input type="hidden" name="record_ids[]" value="${+i}">`).join('');
                $('closeTitle').textContent = ids.length === 1 ? 'Close ' + (name || 'record') : 'Close ' + ids.length + ' records';
                $('close_remarks').value = '';
                closeModal.show();
            }
            $('bulkCloseBtn')?.addEventListener('click', () => askClose([...grid.selected]));

            /* ---------- form ---------- */
            const panel = new bootstrap.Offcanvas($('epForm'));
            const form = $('recForm');
            const CLASS_OPTS = <?= json_encode(array_map(fn($c) => [$c['id'], $c['name']], $classes), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const TODAY = <?= json_encode(date('Y-m-d')) ?>;
            const FEE_READY = <?= $feeReady ? 'true' : 'false' ?>;
            const PLANS = <?= json_encode($plans, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const LOCS = <?= json_encode($locations, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const FEES = <?= json_encode($feeRows, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const CLASS_VALUE = <?= json_encode(array_column($classes, 'value', 'id'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            // Fee from the fee plan: every structured fee for class + plan + centre on the date (centre rows first, else rows with no centre)
            // Plans that have a fee for this class at this centre on the date (or a fee for all centres)
            function plansFor(classId, loc, date) {
                const cv = CLASS_VALUE[classId];
                if (!cv) return [];
                const names = new Set(FEES.filter(f => f[0] === cv && f[4] <= date && f[5] >= date && (f[2] === null || String(f[2]) === String(loc))).map(f => f[1]));
                return PLANS.filter(p => names.has(p.name)).concat([...names].filter(n => !PLANS.some(p => p.name === n)).map(n => ({ name: n, division: null })));
            }
            function fillPlans(k, classId, loc, date) {
                const sel = kf(k, 'plan'), key = classId + '|' + loc + '|' + date;
                if (sel.dataset.key === key) return;
                sel.dataset.key = key;
                const keep = sel.value || sel.dataset.want || '';
                const opt = p => `<option value="${esc(p.name)}">${esc(p.name)}${p.division ? ' (' + esc(p.division) + ')' : ''}</option>`;
                let hint = '';
                if (!classId || (!loc && LOCS.length)) {
                    sel.innerHTML = `<option value="">Choose ${!classId ? 'class' : 'centre'} first</option>`;
                    sel.disabled = true;
                } else {
                    const list = plansFor(classId, loc, date);
                    sel.disabled = false;
                    if (list.length) sel.innerHTML = '<option value="">Choose plan</option>' + list.map(opt).join('');
                    else {
                        // nothing set up for this class and centre: all plans, fee typed by hand
                        sel.innerHTML = '<option value="">Choose plan</option>' + PLANS.map(opt).join('');
                        hint = 'No plan has a fee for this class at this centre yet, so all plans are shown.';
                    }
                    sel.value = [...sel.options].some(o => o.value === keep) ? keep : '';
                    if (keep && !sel.value) hint = (hint ? hint + ' ' : '') + `“${keep}” has no fee for this class and centre, so it was cleared.`;
                    delete sel.dataset.want;
                }
                k.querySelector('.kid-planhint').textContent = hint;
            }
            function planFee(classId, plan, loc, date) {
                const cv = CLASS_VALUE[classId];
                if (!cv || !plan) return null;
                const rows = FEES.filter(f => f[0] === cv && f[1] === plan && f[4] <= date && f[5] >= date);
                const here = rows.filter(f => f[2] !== null && String(f[2]) === String(loc));
                const use = here.length ? here : rows.filter(f => f[2] === null);
                if (!use.length) return null;
                return { total: use.reduce((t, f) => t + f[3], 0), lines: use.map(f => [f[6], f[3]]), general: !here.length };
            }
            let dirty = false, editing = null;
            const adm = () => $('vt_adm').checked;

            function kidHtml() {
                return `<div class="ep-kid ep-box">
                    <div class="ep-kid-h"><span class="kid-no">Child</span><button type="button" class="btn btn-sm btn-link text-danger p-0" data-rmkid><i class="bi bi-x-lg"></i> Remove</button></div>
                    <div class="row g-2">
                        <div class="col-sm-7"><label class="form-label req">Child's name</label><input type="text" class="form-control" data-f="name" maxlength="120" required></div>
                        <div class="col-sm-5"><label class="form-label req">Date of birth</label><input type="date" class="form-control" data-f="date_of_birth" max="${TODAY}" required><div class="form-text kid-age"></div></div>
                        <div class="col-sm-5"><label class="form-label kid-class-l">Class</label><select class="form-select" data-f="class_id"><option value="">Choose class</option>${CLASS_OPTS.map(c => `<option value="${c[0]}">${esc(c[1])}</option>`).join('')}</select></div>
                        <div class="col-sm-7"><label class="form-label">Current or previous school</label><input type="text" class="form-control" data-f="previous_school" maxlength="200"></div>
                        <div class="col-sm-5"><label class="form-label">Aadhaar submitted of</label><select class="form-select" data-f="aadhar_submitted_by"><option value="">Not submitted</option><option value="self">Child</option><option value="mother">Mother</option><option value="father">Father</option><option value="legal guardian">Legal guardian</option></select></div>
                        <div class="col-sm-7"><label class="form-label">Aadhaar number</label><input type="text" class="form-control" data-f="aadhar_number" inputmode="numeric" maxlength="14" pattern="\\d{4}\\s?\\d{4}\\s?\\d{4}" placeholder="12 digits"></div>
                        ${FEE_READY ? `
                        <div class="col-12 adm-only" ${adm() ? '' : 'hidden'}>
                            <div class="row g-2 align-items-end">
                                <div class="col-sm-5"><label class="form-label req">Plan</label><select class="form-select" data-f="plan" disabled><option value="">Choose class first</option></select><div class="form-text kid-planhint"></div></div>
                                <div class="col-sm-7"><div class="kid-fee small"></div></div>
                                <div class="col-sm-5 kid-manual" hidden><label class="form-label req">Fee (₹)</label><input type="number" class="form-control" data-f="gross_fee" min="0" step="0.01"></div>
                                <div class="col-sm-7"><label class="form-label">Discount</label><div class="input-group"><input type="number" class="form-control" data-f="discount_value" min="0" step="0.01" placeholder="0"><select class="form-select" data-f="discount_type" style="max-width:90px"><option value="amount">₹</option><option value="percent">%</option></select></div><div class="form-text kid-disc"></div></div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-4 adm-only" ${adm() ? '' : 'hidden'}><label class="form-label">Final fee (₹)</label><input type="number" class="form-control bg-light" data-f="total_fee" readonly tabindex="-1"></div>` : `
                        <div class="col-6 col-sm-4 adm-only" ${adm() ? '' : 'hidden'}><label class="form-label req">Total fee (₹)</label><input type="number" class="form-control" data-f="total_fee" min="0" step="0.01"></div>`}
                        <div class="col-6 col-sm-4 adm-only" ${adm() ? '' : 'hidden'}><label class="form-label req">Paid now (₹)</label><input type="number" class="form-control" data-f="deposited_amount" min="0" step="0.01"></div>
                        <div class="col-12 col-sm-4 adm-only" ${adm() ? '' : 'hidden'}><label class="form-label">Due</label><div class="form-control bg-light kid-due">₹0</div></div>
                    </div></div>`;
            }
            const kids = () => [...$('kids').querySelectorAll('.ep-kid')];
            const kf = (k, f) => k.querySelector(`[data-f="${f}"]`);
            function renumber() {
                const list = kids(), many = list.length > 1;
                list.forEach((k, i) => {
                    k.querySelector('.kid-no').textContent = many ? 'Child ' + (i + 1) : 'Child';
                    k.querySelector('[data-rmkid]').hidden = !many;
                    k.querySelectorAll('[data-f]').forEach(el => el.name = `children[${i}][${el.dataset.f}]`);
                    k.classList.toggle('ep-box', true);
                });
                $('kidsTitle').textContent = many ? list.length + ' children' : 'Child';
                $('kidsHint').hidden = !many;
                $('addKid').hidden = !!editing || list.length >= 10;
            }
            function addKid(copyFrom) {
                $('kids').insertAdjacentHTML('beforeend', kidHtml());
                const k = kids().at(-1);
                // reuse what brothers and sisters usually share
                if (copyFrom) {
                    kf(k, 'previous_school').value = kf(copyFrom, 'previous_school').value;
                    if (FEE_READY) kf(k, 'plan').dataset.want = kf(copyFrom, 'plan').value;
                    const by = kf(copyFrom, 'aadhar_submitted_by').value;
                    if (by && by !== 'self') { kf(k, 'aadhar_submitted_by').value = by; kf(k, 'aadhar_number').value = kf(copyFrom, 'aadhar_number').value; }
                }
                renumber();
                syncForm();
                return k;
            }
            $('addKid').addEventListener('click', () => { const k = addKid(kids().at(-1)); dirty = true; kf(k, 'name').focus(); });
            $('kids').addEventListener('click', e => {
                if (!e.target.closest('[data-rmkid]')) return;
                const k = e.target.closest('.ep-kid');
                if ((kf(k, 'name').value || kf(k, 'date_of_birth').value) && !confirm('Remove this child from the form?')) return;
                k.remove();
                renumber();
                syncForm();
            });

            function syncForm() {
                const a = adm();
                form.querySelectorAll('.adm-only').forEach(el => el.hidden = !a);
                ['f_family', 'f_income', 'f_fdate', 'f_fmonth'].forEach(i => $(i).required = a);
                // Paid by only makes sense when something is paid now
                const anyPaid = kids().some(k => (+kf(k, 'deposited_amount').value || 0) > 0);
                const modeOn = a && anyPaid;
                $('f_mode').disabled = !modeOn;
                $('f_mode').required = modeOn;
                if (!modeOn) $('f_mode').value = '';
                $('modeHint').hidden = !a || anyPaid;
                const online = modeOn && ['online', 'both'].includes($('f_mode').value);
                const both = modeOn && $('f_mode').value === 'both';
                $('txnBox').hidden = !online;
                $('txnNote').textContent = both ? '(of the online part)' : '';
                $('f_txn').required = online;
                let tot = 0, paid = 0;
                const feeDate = $('f_fdate').value || TODAY, loc = $('f_loc') ? $('f_loc').value : '';
                if ($('f_loc')) $('f_loc').required = a;
                kids().forEach(k => {
                    if (FEE_READY) {
                        fillPlans(k, kf(k, 'class_id').value, loc, feeDate);
                        const plan = kf(k, 'plan').value, cls = kf(k, 'class_id').value;
                        kf(k, 'plan').required = a;
                        kf(k, 'class_id').required = a;
                        k.querySelector('.kid-class-l').classList.toggle('req', a);
                        const fee = planFee(cls, plan, loc, feeDate);
                        const box = k.querySelector('.kid-fee'), man = k.querySelector('.kid-manual');
                        let gross = 0;
                        if (!cls || !plan || (!loc && LOCS.length)) {
                            // the Plan box already says what to choose first; only prompt once a plan can be picked
                            box.innerHTML = cls && (loc || !LOCS.length) && !plan ? '<span class="text-muted">Choose a plan to see the fee.</span>' : '';
                            man.hidden = true;
                        } else if (fee) {
                            gross = fee.total;
                            box.innerHTML = `<b>From the fee plan:</b> ${fee.lines.map(l => esc(l[0]) + ' ' + inr(l[1])).join(' + ')}${fee.lines.length > 1 ? ' = <b>' + inr(fee.total) + '</b>' : ''}${fee.general ? ' <span class="text-muted">(fee for all centres)</span>' : ''}`;
                            man.hidden = true;
                        } else {
                            box.innerHTML = '<span class="text-danger">No fee in the fee plan for this class, plan and centre. Enter it, or add it in Fee Structure Management.</span>';
                            man.hidden = false;
                            gross = +kf(k, 'gross_fee').value || 0;
                        }
                        kf(k, 'gross_fee').required = a && !man.hidden;
                        const dv = +kf(k, 'discount_value').value || 0, pct = kf(k, 'discount_type').value === 'percent';
                        let disc = pct ? Math.round(gross * dv) / 100 : dv;
                        let msg = '';
                        if (dv > 0 && pct && dv > 100) msg = 'Cannot be more than 100%.';
                        else if (disc > gross && gross > 0) msg = 'Cannot be more than the fee.';
                        kf(k, 'discount_value').setCustomValidity(msg);
                        kf(k, 'discount_value').max = pct ? 100 : (gross || '');
                        k.querySelector('.kid-disc').innerHTML = msg ? '<span class="text-danger">' + msg + '</span>' : (dv > 0 && gross ? (pct ? inr(disc) + ' off' : (Math.round(disc * 1000 / gross) / 10) + '% off') : '');
                        kf(k, 'total_fee').value = gross ? Math.max(0, Math.round((gross - Math.min(disc, gross)) * 100) / 100) : '';
                    }
                    const dep = kf(k, 'deposited_amount');
                    const t = +kf(k, 'total_fee').value || 0, p = +dep.value || 0;
                    kf(k, 'total_fee').required = dep.required = a;
                    kf(k, 'deposited_amount').max = t || '';
                    k.querySelector('.kid-due').textContent = '₹' + Math.max(0, t - p).toLocaleString('en-IN', { maximumFractionDigits: 2 });
                    const ag = age(kf(k, 'date_of_birth').value);
                    k.querySelector('.kid-age').textContent = ag !== '' ? 'Age ' + ag : '';
                    tot += t; paid += p;
                });
                $('splitBox').hidden = !both;
                $('f_cash').required = $('f_online').required = both;
                const money = n => '₹' + (Math.round(n * 100) / 100).toLocaleString('en-IN');
                const r2 = n => Math.round(n * 100) / 100;
                let mismatch = '', status = '', ok = false;
                if (both) {
                    // the box last changed by the person stays; the other is the rest of "paid now"
                    const mine = $('f_' + lastSplit), other = $('f_' + (lastSplit === 'cash' ? 'online' : 'cash'));
                    const top = paid >= 2 ? r2(paid - 1) : '';
                    [mine, other].forEach(x => { x.min = 1; x.max = top; });
                    if (mine.value !== '' && (splitTouched || !editing)) {
                        const v = +mine.value;
                        other.value = v > 0 && v < paid ? r2(paid - v) : '';
                    }
                    const cashT = +$('f_cash').value || 0, onT = +$('f_online').value || 0;
                    const sp = r2(cashT + onT), diff = r2(paid - sp);
                    $('splitTitle').textContent = paid > 0 ? `How was ${money(paid)} paid?` : 'How was it paid?';
                    if (paid > 0 && paid < 2) { status = 'Too small to split'; mismatch = 'Choose Cash or Online for this amount.'; }
                    else if (cashT || onT) {
                        const mv = +mine.value || 0, name = lastSplit === 'cash' ? 'Cash' : 'Online';
                        if (mine.value !== '' && mv >= paid) status = `${name} can be at most ${money(paid - 1)}`;
                        else if (mine.value !== '' && mv <= 0) status = `${name} must be at least ₹1`;
                        else if (cashT <= 0 || onT <= 0) status = 'Cash and online must each be at least ₹1';
                        else if (Math.abs(diff) < 1) { status = '✓ Adds up'; ok = true; }
                        else if (editing && diff < 0) { status = '✓ Whole family payment'; ok = true; }
                        else status = diff > 0 ? `${money(diff)} left` : `${money(-diff)} too much`;
                        if (!ok) mismatch = `Cash + online should come to ${money(paid)}.`;
                    }
                    const pc = sp > 0 ? Math.round(cashT * 100 / sp) : 50;
                    $('sbarC').style.width = pc + '%';
                    $('sbarO').style.width = (100 - pc) + '%';
                    $('slegC').textContent = `Cash ${sp > 0 ? money(cashT) : ''}`;
                    $('slegO').textContent = `Online ${sp > 0 ? money(onT) : ''}`;
                }
                $('f_online').setCustomValidity(mismatch);
                $('splitWarn').textContent = status;
                $('splitWarn').className = 'ep-split-st ' + (ok ? 'ok' : 'bad');
                $('splitWarn').hidden = !status;
                // Family total, in three plain boxes: total fee, paid now, still due
                const n = kids().length;
                const due = r2(tot - paid), pct = tot > 0 ? Math.min(100, Math.round(paid * 100 / tot)) : 0;
                $('feeSum').innerHTML = a && tot > 0 ? `<div class="ep-sum">
                    <div class="ep-sum-row">
                        <div><div class="ep-sum-l">Paid now</div><div class="v g">${money(paid)}</div></div>
                        <div class="end"><div class="ep-sum-l">${due > 0 ? 'Still due' : 'Fully paid'}</div><div class="v ${due > 0 ? 'r' : 'ok'}">${due > 0 ? money(due) : '✓ Nothing due'}</div></div>
                    </div>
                    <div class="ep-prog"><i style="width:${pct}%"></i></div>
                    <div class="ep-sum-f">${pct}% of the total fee of ${money(tot)}${n > 1 ? ' · ' + n + ' children together' : ''}</div></div>` : '';
            }
            // Type one part of a split payment and the other box fills itself with what is left
            let lastSplit = 'cash', splitTouched = false;
            ['cash', 'online'].forEach(w => {
                const box = $('f_' + w);
                box.addEventListener('input', () => { lastSplit = w; splitTouched = true; });   // syncForm then sets the other box
                // when leaving the box, keep it between ₹1 and (paid now − ₹1)
                box.addEventListener('change', () => {
                    const paid = kids().reduce((t, k) => t + (+kf(k, 'deposited_amount').value || 0), 0);
                    if (box.value === '' || paid < 2) return;
                    const v = Math.min(Math.max(+box.value, 1), Math.round((paid - 1) * 100) / 100);
                    if (v !== +box.value) { box.value = v; lastSplit = w; syncForm(); }
                });
            });
            form.addEventListener('input', () => { dirty = true; syncForm(); });
            form.addEventListener('change', syncForm);
            $('f_mobile').addEventListener('input', function() {
                const m = this.value.replace(/\D/g, '').slice(-10);
                const hits = m.length === 10 ? REC.filter(r => r.mobile && r.mobile.replace(/\D/g, '').slice(-10) === m && (!editing || r.id !== editing.id)) : [];
                $('dupHint').innerHTML = hits.length ? `<div class="ep-dup"><i class="bi bi-info-circle"></i> This number was used this year for ${hits.slice(0, 3).map(r => '<b>' + esc(r.name) + '</b> (' + esc(d(r.at)) + ')').join(', ')}${hits.length > 3 ? ' and ' + (hits.length - 3) + ' more' : ''}. Siblings are fine; check it is not a repeat.</div>` : '';
            });
            function openForm(r) {
                editing = r || null;
                splitTouched = false;
                lastSplit = 'cash';
                form.reset();
                form.classList.remove('was-validated');
                $('kids').innerHTML = '';
                $('dupHint').innerHTML = '';
                $('f_id').value = r ? r.id : '';
                $('fSave').name = r ? 'update_record' : 'submit_admission';
                $('fSave').innerHTML = r ? '<i class="bi bi-check2"></i> Save changes' : '<i class="bi bi-check2"></i> Save';
                $('fTitle').textContent = r ? 'Edit ' + r.name : 'New visit';
                $('fSub').textContent = r ? 'Ref no. ' + r.ref : 'Record a parent\'s enquiry or a new admission. Add brothers and sisters together.';
                $('fNote').textContent = r ? '' : 'It will appear under Active.';
                if (r) (r.visit === 'taking admission' ? $('vt_adm') : $('vt_inq')).checked = true;
                const k = addKid(null);
                if (r) {
                    const set = (el, v) => el.value = v ?? '';
                    set(kf(k, 'name'), r.name); set(kf(k, 'date_of_birth'), r.dob); set(kf(k, 'class_id'), r.class_id); set(kf(k, 'previous_school'), r.school);
                    set(kf(k, 'aadhar_submitted_by'), r.aadhar_by); set(kf(k, 'aadhar_number'), r.aadhar); set(kf(k, 'total_fee'), r.total); set(kf(k, 'deposited_amount'), r.paid); set($('f_cash'), r.cash); set($('f_online'), r.online);
                    if (FEE_READY) { kf(k, 'plan').dataset.want = r.plan || ''; kf(k, 'plan').dataset.key = ''; set(kf(k, 'gross_fee'), r.gross); set(kf(k, 'discount_value'), r.disc_value); kf(k, 'discount_type').value = r.disc_type || 'amount'; if ($('f_loc')) set($('f_loc'), r.location_id); }
                    set($('f_mobile'), r.mobile); set($('f_address'), r.address); set($('f_family'), r.family); set($('f_income'), r.income);
                    set($('f_fdate'), r.fee_date); set($('f_fmonth'), r.fee_month); set($('f_mode'), r.mode); set($('f_txn'), r.txn); set($('f_remarks'), r.remarks);
                } else {
                    $('f_fdate').value = TODAY;
                    $('f_fmonth').value = TODAY.slice(0, 7);
                }
                renumber();
                syncForm();
                dirty = false;
                panel.show();
                setTimeout(() => (r ? kf(k, 'name') : $('vt_inq')).focus(), 300);
            }
            $('btnNew').addEventListener('click', () => openForm(null));
            $('epForm').addEventListener('hide.bs.offcanvas', e => { if (dirty && !form.dataset.saving && !confirm('Close without saving?')) e.preventDefault(); });
            form.addEventListener('submit', e => {
                syncForm();
                if (!form.querySelector('[name=visit_type]:checked')) {
                    e.preventDefault();
                    alert('Choose Enquiry or Admission first.');
                    return;
                }
                kids().forEach(k => {
                    const p = kf(k, 'deposited_amount'), t = kf(k, 'total_fee');
                    p.setCustomValidity(adm() && +p.value > +t.value ? 'Cannot be more than the total fee' : '');
                });
                if (!form.checkValidity()) {
                    e.preventDefault();
                    form.classList.add('was-validated');
                    form.querySelector(':invalid')?.focus();
                    return;
                }
                const n = kids().length;
                if (n > 1 && !confirm(`Save ${n} separate records, one for each child?`)) { e.preventDefault(); return; }
                form.dataset.saving = '1';
                const b = $('fSave');
                const keep = document.createElement('input');
                keep.type = 'hidden';
                keep.name = b.name;
                keep.value = '1';
                form.appendChild(keep);
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });

            setTab(tab, false);
        })();
    </script>
</body>

</html>
