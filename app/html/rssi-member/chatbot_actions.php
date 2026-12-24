<?php
/**
 * Portal assistant: things the user can DO from the chat (apply leave, raise exception, raise ticket, redeem gems).
 *
 * Two steps, always:
 *   1. The AI collects the details and calls prepare_* . We validate with the same rules as the page and,
 *      if everything is fine, store a pending request (chatbot_action) and show the user a summary card.
 *   2. Only when the user clicks "Confirm & submit" does chatbot_api.php call rcb_action_confirm(): it
 *      validates again (data may have changed) and saves exactly like the page does, including emails.
 * The AI itself can never submit anything.
 */

require_once __DIR__ . '/schedule_helper.php';   // validateExceptionRequest() - same rules as the exception page

const RCB_ACTION_TTL_MIN = 15;

/* ---------------- definitions: page gate, inputs, validate(), execute() ---------------- */

function rcb_action_defs()
{
    return [
        'leave' => ['page' => 'leave.php', 'title' => 'Leave application', 'validate' => 'rcb_leave_validate', 'execute' => 'rcb_leave_execute'],
        'exception' => ['page' => 'exception-portal.php', 'title' => 'Attendance exception', 'validate' => 'rcb_exception_validate', 'execute' => 'rcb_exception_execute'],
        'ticket' => ['page' => 'create_ticket.php', 'title' => 'Support ticket', 'validate' => 'rcb_ticket_validate', 'execute' => 'rcb_ticket_execute'],
        'gems' => ['page' => 'redeem_gems.php', 'title' => 'Gems redemption', 'validate' => 'rcb_gems_validate', 'execute' => 'rcb_gems_execute'],
    ];
}

/** Tool declarations for the AI (added to the lookup list when the user can open the page). */
function rcb_action_tools()
{
    $S = fn(array $props, array $required = []) => ['type' => 'OBJECT', 'properties' => (object)$props] + ($required ? ['required' => $required] : []);
    $str = fn($d) => ['type' => 'STRING', 'description' => $d];
    $bool = fn($d) => ['type' => 'BOOLEAN', 'description' => $d];
    return [
        'prepare_leave_application' => [
            'action' => 'leave',
            'description' => "Prepare a leave application for the user (does NOT submit). Ask the user for every detail first. Returns missing fields / errors to ask about, or a summary the user must confirm with the button. "
                . "Leave types: Sick Leave, Casual Leave, Leave Without Pay (not interns), Adjustment Leave (interns only). Casual Leave only for future dates. Half day only for a single date and needs a shift. "
                . "Sick and Casual Leave need a leave category (the tool returns the list if missing). Sick Leave needs the user's confirmation that they will submit medical documents if the leave is more than 2 days.",
            'params' => $S([
                'leave_type' => $str('Sick Leave | Casual Leave | Leave Without Pay | Adjustment Leave'),
                'from_date' => $str('YYYY-MM-DD'),
                'to_date' => $str('YYYY-MM-DD (same as from_date for one day)'),
                'half_day' => $bool('true for a half day (single date only)'),
                'shift' => $str('For half day: Morning / Afternoon, or for non full-time staff: Morning First Half, Morning Second Half, Afternoon First Half, Afternoon Second Half'),
                'category' => $str('Leave category from the list (Sick/Casual Leave)'),
                'medical_docs_confirmed' => $bool('Sick Leave: user confirms they will submit supporting medical documents if the leave is more than 2 days'),
                'comment' => $str('Optional remarks'),
            ]),
        ],
        'prepare_exception_request' => [
            'action' => 'exception',
            'description' => "Prepare an attendance exception request (does NOT submit). Ask the user for the details first. Types: entry (late-entry, missed-entry) or exit (early-exit, missed-exit). "
                . "Date must be today or within the last 3 days. Late entry: at most 1 hour after reporting time; early exit: at most 1 hour before exit time. Returns errors or a summary to confirm.",
            'params' => $S([
                'exception_type' => $str('entry or exit'),
                'sub_type' => $str('late-entry | missed-entry | early-exit | missed-exit'),
                'date_time' => $str('Actual entry/exit date and time, YYYY-MM-DD HH:MM (24h)'),
                'reason' => $str('Reason for the exception'),
            ]),
        ],
        'prepare_support_ticket' => [
            'action' => 'ticket',
            'description' => "Prepare a support ticket (does NOT submit). Ask the user for a short summary, a detailed description, severity and category. Returns the category list if missing, errors, or a summary to confirm. "
                . "Incidents, memos, escalations and file attachments must be raised on the Create Ticket page.",
            'params' => $S([
                'short_description' => $str('One-line summary'),
                'long_description' => $str('Detailed description'),
                'severity' => $str('Low | Medium | High | Critical'),
                'category' => $str('Category from the list'),
            ]),
        ],
        'prepare_gems_redemption' => [
            'action' => 'gems',
            'description' => "Prepare a gems redemption request (does NOT submit). Needs number of gems and redeem type (Voucher or Bank payment). Allowed only when the gems balance is at least 1000 and not more than the balance.",
            'params' => $S([
                'gems' => ['type' => 'INTEGER', 'description' => 'Number of gems to redeem'],
                'redeem_type' => $str('Voucher | Bank payment'),
            ]),
        ],
    ];
}

/* ---------------- helpers ---------------- */

function rcb_pick($value, array $choices)
{
    $v = mb_strtolower(trim((string)$value));
    if ($v === '') return null;
    foreach ($choices as $key => $label) {
        $k = is_int($key) ? $label : $key;
        if ($v === mb_strtolower($k) || $v === mb_strtolower($label)) return $k;
    }
    foreach ($choices as $key => $label) {   // loose match: "sick" -> Sick Leave, "fever" -> Fever/Cough/Cold
        $k = is_int($key) ? $label : $key;
        if (mb_strlen($v) >= 3 && (mb_stripos($label, $v) !== false || mb_stripos($k, $v) !== false)) return $k;
    }
    return null;
}

function rcb_strict_date($v)
{
    $v = trim((string)$v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return null;
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y) ? $v : null;
}

function rcb_fmt_date($d)
{
    return date('j M Y (D)', strtotime($d));
}

function rcb_me()
{
    global $associatenumber, $con;
    static $me = null;
    if ($me === null) {
        $r = pg_query_params($con, "SELECT associatenumber, fullname, email, position, job_type, supervisor FROM rssimyaccount_members WHERE associatenumber=$1", [$associatenumber]);
        $me = ($r ? pg_fetch_assoc($r) : null) ?: ['associatenumber' => $associatenumber];
    }
    return $me;
}

function rcb_leave_categories()
{
    return [
        'Sick Leave' => ["Abdominal/Pelvic pain", "Anemia", "Appendicitis / Pancreatitis", "Asthma / bronchitis / pneumonia", "Burns", "Cancer -Carcinoma/ Malignant neoplasm",
            "Cardiac related ailments or Heart Disease", "Chest Pain", "Convulsions/ Epilepsy", "Dental Related Ailments - Tooth Ache / Impacted Tooth", "Emotional Well Being",
            "Digestive System Disorders/Indigestion/Food Poisoning/Diarrhea/Dysentry/Gastritis & Enteritis", "Excessive vomiting in pregnancy/Pregnancy induced hypertension",
            "Eye Related Ailments -Low Vision/Blindness/Eye Infections", "Fever/Cough/Cold",
            "Fracture/Injury/Dislocation/Sprain/Strain of joints/Ligaments of knee/Internal derangement/Other Orthopedic related ailments",
            "Gynecological Ailments/Disorders -Endometriosis/Fibroids", "Haemorrhoids (Piles)/Fissure/Fistula", "Headache/Nausea/Vomiting", "Hernia - Inguinal / Umbilical / Ventral",
            "Hepatitis", "Liver Related Ailments", "Maternity-Normal Delivery/Caesarean Section/Abortion", "Nervous Disorders", "Quarantine Leave",
            "Respiratory Related Ailments-Sinusitis/Tonsillitis,/Chronic rhinitis/Nasopharyngitis and pharyngitis/Congenital malformations of nose bronchitis",
            "Skin Related Ailments-Abscess/Swelling", "Spondilitis/ Intervertebral Disc Disorders / Spondylosis", "Urinary Tract Infections/Disorders", "Varicose veins of other sites"],
        'Casual Leave' => ["Earned/Vacation/Privilege Leave", "Sabbatical Leave", "Marriage leave", "Compensatory leaves", "Maternity Leave", "Paternity leaves", "Compassionate leaves", "Other"],
    ];
}

function rcb_leave_balance($assoc, $type, $ly)
{
    $r = rcb_one("SELECT
            (SELECT COALESCE(SUM(allo_daycount),0) FROM leaveallocation WHERE allo_applicantid=$1 AND allo_leavetype=$2 AND allo_academicyear=$3)
          + (SELECT COALESCE(SUM(adj_day),0) FROM leaveadjustment WHERE adj_applicantid=$1 AND adj_leavetype=$2 AND adj_academicyear=$3)
          - (SELECT COALESCE(SUM(days),0) FROM leavedb_leavedb WHERE applicantid=$1 AND typeofleave=$2 AND lyear=$3 AND (status<>'Rejected' OR status IS NULL)) AS bal", [$assoc, $type, $ly]);
    return (float)$r['bal'];
}

/* ================= LEAVE (same rules as leave.php) ================= */

function rcb_leave_validate(array $a)
{
    $me = rcb_me();
    $isIntern = ($me['position'] ?? '') === 'Intern';
    $types = $isIntern ? ['Sick Leave', 'Casual Leave', 'Adjustment Leave'] : ['Sick Leave', 'Casual Leave', 'Leave Without Pay'];
    $missing = [];
    $errors = [];
    $choices = [];

    $type = rcb_pick($a['leave_type'] ?? '', $types);
    if (!$type) {
        if (!empty($a['leave_type'])) $errors[] = "'" . $a['leave_type'] . "' is not available for you. Choose one of: " . implode(', ', $types) . '.';
        else $missing[] = 'leave_type';
        $choices['leave_type'] = $types;
    }
    $from = rcb_strict_date($a['from_date'] ?? '');
    $to = rcb_strict_date(($a['to_date'] ?? '') !== '' ? $a['to_date'] : ($a['from_date'] ?? ''));
    if (!$from) $missing[] = 'from_date (YYYY-MM-DD)';
    if (!$to) $missing[] = 'to_date (YYYY-MM-DD)';
    if ($from && $to && $to < $from) $errors[] = 'The end date is before the start date.';

    $half = !empty($a['half_day']);
    $shift = null;
    $fullTime = ($me['job_type'] ?? '') === 'Full-time';
    $shifts = $fullTime ? ['MOR' => 'Morning', 'AFN' => 'Afternoon']
        : ['MFH' => 'Morning First Half', 'MSH' => 'Morning Second Half', 'AFH' => 'Afternoon First Half', 'ASH' => 'Afternoon Second Half'];
    if ($half) {
        if ($from && $to && $from !== $to) $errors[] = 'Half day is only possible for a single date.';
        $shift = rcb_pick($a['shift'] ?? '', $shifts);
        if (!$shift) { $missing[] = 'shift'; $choices['shift'] = array_values($shifts); }
    }

    $category = null;
    if ($type === 'Sick Leave' || $type === 'Casual Leave') {
        $cats = rcb_leave_categories()[$type];
        $category = rcb_pick($a['category'] ?? '', $cats);
        if (!$category) { $missing[] = 'category'; $choices['category'] = $cats; }
    }
    if ($type === 'Sick Leave' && empty($a['medical_docs_confirmed'])) {
        $missing[] = 'medical_docs_confirmed (ask: "Do you confirm you will submit supporting medical documents if the leave is more than 2 days?")';
    }

    $today = date('Y-m-d');
    if ($type === 'Casual Leave' && $from && ($from <= $today || $to <= $today)) {
        $errors[] = 'Casual Leave can only be applied for future dates. For today or past dates use Sick Leave' . ($isIntern ? ' or Adjustment Leave.' : ' or Leave Without Pay.');
    }

    $days = null;
    if ($from && $to && $to >= $from) {
        $n = round((strtotime($to) - strtotime($from)) / 86400 + 1);
        $days = $half ? $n / 2 : $n;
    }
    $ly = rcb_academic_year();   // stored as the current academic year, like the page
    if ($type && $days && in_array($type, ['Sick Leave', 'Casual Leave'], true)) {
        $bal = rcb_leave_balance($me['associatenumber'], $type, $ly);
        if ($bal < $days) $errors[] = "You have only $bal day(s) of $type left, but this request needs $days.";
    }
    if ($half && $from && in_array($type, ['Sick Leave', 'Casual Leave'], true)) {
        $ex = rcb_one("SELECT typeofleave FROM leavedb_leavedb WHERE applicantid=$1 AND fromdate=$2 AND halfday=1 LIMIT 1", [$me['associatenumber'], $from]);
        if ($ex && in_array($ex['typeofleave'], ['Sick Leave', 'Casual Leave'], true) && $ex['typeofleave'] !== $type) {
            $errors[] = "You already have a half-day {$ex['typeofleave']} on this date. Mixing Sick Leave and Casual Leave is not allowed; use the same type or Leave Without Pay.";
        }
    }

    if ($missing || $errors) return ['ok' => false, 'missing' => $missing, 'errors' => $errors, 'choices' => $choices];

    $comment = mb_substr(trim((string)($a['comment'] ?? '')), 0, 500);
    $summary = [
        ['Leave type', $type],
        ['Dates', $from === $to ? rcb_fmt_date($from) : rcb_fmt_date($from) . ' to ' . rcb_fmt_date($to)],
        ['Days', $days . ($half ? ' (half day, ' . $shifts[$shift] . ')' : '')],
    ];
    if ($category) $summary[] = ['Category', $category];
    if ($comment !== '') $summary[] = ['Remarks', $comment];
    $notes = [];
    if ($type === 'Sick Leave') $notes[] = 'To attach a medical document, apply from the Apply for Leave page instead.';
    return ['ok' => true, 'summary' => $summary, 'notes' => $notes, 'data' => compact('type', 'from', 'to', 'half', 'shift', 'category', 'comment', 'days', 'ly') + ['ack' => $type === 'Sick Leave' ? 1 : 0]];
}

function rcb_leave_execute(array $d)
{
    global $con;
    $me = rcb_me();
    $leaveid = 'RSL' . time();
    $now = date('Y-m-d H:i:s');
    $ok = pg_query_params($con, "INSERT INTO leavedb_leavedb (timestamp, leaveid, applicantid, fromdate, todate, typeofleave, creason, appliedby, lyear, applicantcomment, days, halfday, doc, ack, shift)
        VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,NULL,$13,$14)",
        [$now, $leaveid, $me['associatenumber'], $d['from'], $d['to'], $d['type'], $d['category'], $me['associatenumber'], $d['ly'],
            htmlspecialchars($d['comment'], ENT_QUOTES, 'UTF-8'), $d['days'], $d['half'] ? 1 : 0, (string)$d['ack'], $d['shift']]);
    if (!$ok) return ['ok' => false, 'message' => 'The leave request could not be saved. Please try again or use the Apply for Leave page.'];

    if (!empty($me['email']) && function_exists('sendEmail')) {
        $sup = rcb_one("SELECT COALESCE(NULLIF(alt_email,''), email) AS email FROM rssimyaccount_members WHERE associatenumber=$1", [$me['supervisor'] ?? '']);
        try {
            sendEmail("leaveapply", [
                "leaveid" => $leaveid, "applicantid" => $me['associatenumber'], "applicantname" => $me['fullname'],
                "fromdate" => date("d/m/Y", strtotime($d['from'])), "todate" => date("d/m/Y", strtotime($d['to'])),
                "typeofleave" => $d['type'], "category" => $d['category'], "day" => $d['days'], "now" => date("d/m/Y g:i a", strtotime($now)),
            ], $me['email'], true, $sup['email'] ?? '');
        } catch (Throwable $e) { error_log('chatbot leave email: ' . $e->getMessage()); }
    }
    return ['ok' => true, 'message' => "Your leave request has been submitted. Leave ID **$leaveid**. Your supervisor will review it; you can follow it in [My Leave Record](my_leave.php)."];
}

/* ================= EXCEPTION (same rules as exception-portal.php) ================= */

function rcb_exception_validate(array $a)
{
    global $con, $associatenumber;
    $missing = [];
    $type = rcb_pick($a['exception_type'] ?? '', ['entry' => 'Entry', 'exit' => 'Exit']);
    $subs = ['late-entry' => 'Late Entry', 'missed-entry' => 'Missed Entry (Missed Punch In)', 'early-exit' => 'Early Exit', 'missed-exit' => 'Missed Exit (Missed Punch Out)'];
    $sub = rcb_pick($a['sub_type'] ?? '', $subs);
    if (!$type && $sub) $type = str_contains($sub, 'entry') ? 'entry' : 'exit';
    if (!$type) $missing[] = 'exception_type (entry or exit)';
    if (!$sub) $missing[] = 'sub_type (late-entry, missed-entry, early-exit, missed-exit)';
    $dt = trim((string)($a['date_time'] ?? ''));
    $ts = $dt !== '' ? strtotime($dt) : false;
    if (!$ts) $missing[] = 'date_time (YYYY-MM-DD HH:MM)';
    $reason = mb_substr(trim((string)($a['reason'] ?? '')), 0, 500);
    if ($reason === '') $missing[] = 'reason';
    if ($missing) return ['ok' => false, 'missing' => $missing, 'errors' => [], 'choices' => ['sub_type' => array_values($subs)]];

    $dtStr = date('Y-m-d H:i', $ts);
    $start = $type === 'entry' ? $dtStr : null;
    $end = $type === 'exit' ? $dtStr : null;
    $check = validateExceptionRequest($con, $associatenumber, $type, $sub, $start, $end);
    if (!$check['valid']) return ['ok' => false, 'missing' => [], 'errors' => [$check['message']]];

    $dup = rcb_one("SELECT status FROM exception_requests WHERE submitted_by=$1 AND exception_type=$2 AND sub_exception_type=$3
        AND (start_date_time::date = $4::date OR end_date_time::date = $4::date) AND status <> 'Rejected' LIMIT 1", [$associatenumber, $type, $sub, date('Y-m-d', $ts)]);
    if ($dup) return ['ok' => false, 'missing' => [], 'errors' => ["You already have a {$dup['status']} {$subs[$sub]} request for " . date('j M Y', $ts) . '.']];

    $summary = [['Exception', ucfirst($type) . ' - ' . $subs[$sub]], ['Date & time', date('j M Y, g:i A', $ts)], ['Reason', $reason]];
    if (!empty($check['reporting_time']) && $sub === 'late-entry') $summary[] = ['Your reporting time', date('g:i A', strtotime($check['reporting_time']))];
    if (!empty($check['exit_time']) && $sub === 'early-exit') $summary[] = ['Your exit time', date('g:i A', strtotime($check['exit_time']))];
    return ['ok' => true, 'summary' => $summary, 'notes' => [], 'data' => compact('type', 'sub', 'start', 'end', 'reason')];
}

function rcb_exception_execute(array $d)
{
    global $con;
    $me = rcb_me();
    $now = date('Y-m-d H:i:s');
    $r = pg_query_params($con, "INSERT INTO exception_requests (exception_type, sub_exception_type, start_date_time, end_date_time, reason, submitted_on, submitted_by, status)
        VALUES ($1,$2,$3,$4,$5,$6,$7,'Pending') RETURNING id",
        [$d['type'], $d['sub'], $d['start'], $d['end'], htmlspecialchars($d['reason'], ENT_QUOTES, 'UTF-8'), $now, $me['associatenumber']]);
    if (!$r) return ['ok' => false, 'message' => 'The exception request could not be saved. Please try again or use the Raise Exception page.'];
    $id = pg_fetch_result($r, 0, 0);
    if (!empty($me['email']) && function_exists('sendEmail')) {
        try {
            sendEmail("exceptionapply", [
                "id" => $id, "submittedBy" => $me['associatenumber'], "applicantname" => $me['fullname'],
                "dateTime" => date("d/m/Y g:i a", strtotime($d['start'] ?: $d['end'])), "exceptionType" => $d['sub'],
                "reason" => $d['reason'], "now" => date("d/m/Y g:i a", strtotime($now)),
            ], $me['email']);
        } catch (Throwable $e) { error_log('chatbot exception email: ' . $e->getMessage()); }
    }
    return ['ok' => true, 'message' => "Your exception request has been submitted. Request ID **$id**. It will be reviewed in the Exception Dashboard."];
}

/* ================= SUPPORT TICKET (same as create_ticket.php, action = support ticket) ================= */

function rcb_ticket_categories()
{
    try {
        return array_column(rcb_q("SELECT category_name FROM ticket_categories WHERE category_type='support_ticket' ORDER BY category_name"), 'category_name');
    } catch (Throwable $e) {
        return [];
    }
}

function rcb_ticket_validate(array $a)
{
    $missing = [];
    $errors = [];
    $choices = [];
    $short = mb_substr(trim((string)($a['short_description'] ?? '')), 0, 200);
    $long = mb_substr(trim((string)($a['long_description'] ?? '')), 0, 3000);
    if ($short === '') $missing[] = 'short_description';
    if ($long === '') $missing[] = 'long_description';
    $sev = rcb_pick($a['severity'] ?? '', ['Low', 'Medium', 'High', 'Critical']);
    if (!$sev) { $missing[] = 'severity'; $choices['severity'] = ['Low', 'Medium', 'High', 'Critical']; }
    $cats = rcb_ticket_categories();
    $cat = $cats ? rcb_pick($a['category'] ?? '', $cats) : null;
    if ($cats && !$cat) { $missing[] = 'category'; $choices['category'] = $cats; }
    if (!$cats) $errors[] = 'Ticket categories could not be loaded. Please use the Create Ticket page.';
    if ($missing || $errors) return ['ok' => false, 'missing' => $missing, 'errors' => $errors, 'choices' => $choices];
    return ['ok' => true, 'summary' => [['Type', 'Support ticket'], ['Category', $cat], ['Severity', $sev], ['Summary', $short], ['Details', $long]],
        'notes' => ['To attach a file, raise the ticket from the Create Ticket page.'], 'data' => compact('short', 'long', 'sev', 'cat')];
}

function rcb_ticket_execute(array $d)
{
    global $con;
    $me = rcb_me();
    $id = uniqid();
    $now = date('Y-m-d H:i:s');
    $cat = json_encode([$d['cat']]);
    $ok = pg_query_params($con, "INSERT INTO support_ticket (ticket_id, short_description, long_description, upload_file, severity, raised_by, raised_for, timestamp, action, category)
            VALUES ($1,$2,$3,NULL,$4,$5,'[]',$6,'support_ticket',$7)",
            [$id, htmlspecialchars($d['short'], ENT_QUOTES, 'UTF-8'), htmlspecialchars($d['long'], ENT_QUOTES, 'UTF-8'), $d['sev'], $me['associatenumber'], $now, $cat])
        && pg_query_params($con, "INSERT INTO support_ticket_status (ticket_id, status) VALUES ($1, 'Open')", [$id]);
    if (!$ok) return ['ok' => false, 'message' => 'The ticket could not be saved. Please try again or use the Create Ticket page.'];
    if (!empty($me['email']) && function_exists('sendEmail')) {
        try {
            sendEmail("ticketcreate", ["ticket_id" => $id, "short_description" => $d['short'], "severity" => $d['sev'], "category" => $cat,
                "ticket_raisedby_name" => $me['fullname'], "ticket_raisedby_id" => $me['associatenumber'], "timestamp" => date("d/m/Y g:i a", strtotime($now))], $me['email']);
        } catch (Throwable $e) { error_log('chatbot ticket email: ' . $e->getMessage()); }
    }
    return ['ok' => true, 'message' => "Your ticket has been created. Ticket ID **$id**. Follow it in [Ticket Log](ticket_log.php)."];
}

/* ================= GEMS REDEMPTION (same as redeem_gems.php) ================= */

function rcb_gems_balance($assoc)
{
    $earned = (float)rcb_one("SELECT COALESCE(SUM(gems),0) AS g FROM certificate WHERE awarded_to_id=$1", [$assoc])['g'];
    $used = (float)rcb_one("SELECT COALESCE(SUM(redeem_gems_point),0) AS g FROM gems WHERE user_id=$1 AND (reviewer_status IS NULL OR reviewer_status<>'Rejected')", [$assoc])['g'];
    // shared balance with Gems Mart (gems_util.php)
    $mart = (float)rcb_one("SELECT COALESCE(SUM(oi.product_points),0) AS g FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.order_by=$1 AND (oi.status IS NULL OR oi.status<>'Refunded')", [$assoc])['g'];
    return $earned - $used - $mart;
}

function rcb_gems_validate(array $a)
{
    $me = rcb_me();
    $bal = rcb_gems_balance($me['associatenumber']);
    if ($bal < 1000) return ['ok' => false, 'missing' => [], 'errors' => ["Your gems balance is $bal. You can redeem once it reaches at least 1000."]];
    $missing = [];
    $errors = [];
    $n = (int)($a['gems'] ?? 0);
    if ($n <= 0) $missing[] = "gems (1 to $bal)";
    elseif ($n > $bal) $errors[] = "You can redeem at most $bal gems.";
    $type = rcb_pick($a['redeem_type'] ?? '', ['Voucher', 'Bank payment']);
    if (!$type) $missing[] = 'redeem_type (Voucher or Bank payment)';
    if ($missing || $errors) return ['ok' => false, 'missing' => $missing, 'errors' => $errors, 'choices' => ['redeem_type' => ['Voucher', 'Bank payment']]];
    return ['ok' => true, 'summary' => [['Gems', number_format($n)], ['Redeem as', $type], ['Balance after', number_format($bal - $n)]], 'notes' => [], 'data' => ['gems' => $n, 'type' => $type]];
}

function rcb_gems_execute(array $d)
{
    global $con;
    $me = rcb_me();
    $id = 'RSG' . time();
    $now = date('Y-m-d H:i:s');
    $ok = pg_query_params($con, "INSERT INTO gems (redeem_id, user_id, redeem_gems_point, redeem_type, requested_on) VALUES ($1,$2,$3,$4,$5)",
        [$id, $me['associatenumber'], $d['gems'], $d['type'], $now]);
    if (!$ok) return ['ok' => false, 'message' => 'The redemption request could not be saved. Please try again.'];
    if (!empty($me['email']) && function_exists('sendEmail')) {
        try {
            sendEmail("redeem_apply", ["fullname" => $me['fullname'], "user_id1" => $me['associatenumber'], "redeem_id1" => $id,
                "redeem_gems_point" => $d['gems'], "redeem_type" => $d['type'], "now" => date("d/m/Y g:i a", strtotime($now))], $me['email']);
        } catch (Throwable $e) { error_log('chatbot gems email: ' . $e->getMessage()); }
    }
    return ['ok' => true, 'message' => "Your redemption request has been submitted. Redeem ID **$id**. It is now under review."];
}

/* ---------------- prepare / confirm / cancel ---------------- */

/** Called by the AI's prepare_* tool. Stores a pending request when valid. */
function rcb_action_prepare($action, array $args)
{
    global $con, $associatenumber;
    $def = rcb_action_defs()[$action] ?? null;
    if (!$def || !rcb_can_open($def['page'])) return ['error' => 'not_authorized', 'message' => 'The user cannot do this.'];
    $v = ($def['validate'])($args);
    if (!$v['ok']) {
        return array_filter(['ready' => false, 'missing_fields' => $v['missing'] ?? [], 'problems' => $v['errors'] ?? [], 'choices' => $v['choices'] ?? [],
            'instruction' => 'Ask the user for the missing fields (offer the choices) or explain the problems. Do not say it was submitted.'], fn($x) => $x !== [] && $x !== null);
    }
    $token = bin2hex(random_bytes(16));
    pg_query_params($con, "UPDATE chatbot_action SET status='replaced' WHERE associatenumber=$1 AND status='pending'", [$associatenumber]);
    $ok = pg_query_params($con, "INSERT INTO chatbot_action (token, associatenumber, action, payload, summary) VALUES ($1,$2,$3,$4,$5)",
        [$token, $associatenumber, $action, json_encode($args, JSON_UNESCAPED_UNICODE), json_encode(['title' => $def['title'], 'rows' => $v['summary'], 'notes' => $v['notes'] ?? []], JSON_UNESCAPED_UNICODE)]);
    if (!$ok) return ['error' => 'lookup_failed', 'message' => 'Could not prepare the request.'];
    $GLOBALS['RCB_PENDING_CARD'] = ['token' => $token, 'title' => $def['title'], 'rows' => $v['summary'], 'notes' => $v['notes'] ?? []];
    return ['ready' => true, 'summary' => $v['summary'], 'notes' => $v['notes'] ?? [],
        'instruction' => 'A summary card with a "Confirm & submit" button is now shown to the user. Ask them to check it and press the button. It is NOT submitted until they press it.'];
}

/** User pressed Confirm (or Cancel) on the card. */
function rcb_action_confirm($token, $cancel = false)
{
    global $con, $associatenumber;
    pg_query($con, 'BEGIN');
    $r = pg_query_params($con, "SELECT *, (created_at < NOW() - ($3 || ' minutes')::interval) AS is_expired FROM chatbot_action WHERE token=$1 AND associatenumber=$2 FOR UPDATE", [$token, $associatenumber, (string)RCB_ACTION_TTL_MIN]);
    $row = $r ? pg_fetch_assoc($r) : null;
    $fail = function ($msg, $status = null) use ($con, $token) {
        if ($status) pg_query_params($con, "UPDATE chatbot_action SET status=$2, result=$3, done_at=NOW() WHERE token=$1", [$token, $status, $msg]);
        pg_query($con, 'COMMIT');
        return ['ok' => false, 'message' => $msg];
    };
    if (!$row) return $fail('This request was not found. Please ask again.');
    if ($row['status'] !== 'pending') return $fail($row['status'] === 'done' ? 'This request was already submitted.' : 'This request is no longer active. Please ask again.');
    if ($row['is_expired'] === 't') return $fail('This request expired. Please ask again so I can re-check the details.', 'expired');
    if ($cancel) return $fail('Cancelled. Nothing was submitted.', 'cancelled');

    $def = rcb_action_defs()[$row['action']] ?? null;
    if (!$def || !rcb_can_open($def['page'])) return $fail('You cannot do this.', 'failed');
    $v = ($def['validate'])(json_decode($row['payload'], true) ?: []);   // re-check: balances/rules may have changed
    if (!$v['ok']) return $fail('This can no longer be submitted: ' . implode(' ', array_merge($v['errors'] ?? [], $v['missing'] ?? [])), 'failed');
    $res = ($def['execute'])($v['data']);
    if ($res['ok']) {
        pg_query_params($con, "UPDATE chatbot_action SET status='done', result=$2, done_at=NOW() WHERE token=$1", [$token, $res['message']]);
        pg_query($con, 'COMMIT');
    } else {
        pg_query($con, 'ROLLBACK');   // nothing half-saved
        pg_query_params($con, "UPDATE chatbot_action SET status='failed', result=$2, done_at=NOW() WHERE token=$1", [$token, $res['message']]);
    }
    return $res;
}
