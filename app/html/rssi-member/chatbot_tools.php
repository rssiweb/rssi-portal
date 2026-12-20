<?php
/**
 * Portal assistant: safe data lookups ("tools").
 *
 * Rules every lookup follows:
 *  - Fixed, parameterised SQL only. The AI chooses a lookup and fills its parameters; it never writes SQL.
 *  - Each lookup is tied to a portal page. It is offered to the AI only if the user can open that page
 *    (same rules as the sidebar: MenuConfig::canAccessPage + the Inactive-status page list).
 *  - "my_" lookups always use the logged-in user's own ID; there is no parameter to ask for someone else.
 *  - Lookups about other people check the same scope as the page (e.g. supervisors see their own team).
 * Must be required at file level (feedforward_data.php defines a global config).
 */

require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . '/feedforward_data.php';

const RCB_MAX_ROWS = 25;

/* ------------------------------------------------------------------ helpers */

function rcb_q($sql, array $params = [])
{
    global $con;
    $r = pg_query_params($con, $sql, $params);
    if (!$r) throw new RuntimeException('Lookup failed');
    return pg_fetch_all($r) ?: [];
}

function rcb_one($sql, array $params = [])
{
    $rows = rcb_q($sql, $params);
    return $rows[0] ?? null;
}

/** Same page rules as the sidebar and checkPageAccess(). */
function rcb_can_open($page)
{
    global $filterstatus;
    static $cache = [];
    $page = basename(strtok($page, '?'));
    if (isset($cache[$page])) return $cache[$page];
    $inactiveAllowed = ['home', 'leave', 'document', 'my_certificate', 'pay_details', 'allocation', 'my_appraisal',
        'appraisee_response', 'redeem_gems', 'reimbursement', 'reimbursementstatus', 'myprofile'];
    if ($filterstatus !== 'Active' && !in_array(preg_replace('/\.php$/', '', $page), $inactiveAllowed, true)) {
        return $cache[$page] = false;
    }
    return $cache[$page] = MenuConfig::canAccessPage($page);
}

function rcb_is_admin()
{
    global $role, $filterstatus;
    return $role === 'Admin' && $filterstatus === 'Active';
}

function rcb_is_supervisor()
{
    global $associatenumber;
    static $v = null;
    if ($v === null) $v = (bool)rcb_one("SELECT 1 AS x FROM rssimyaccount_members WHERE supervisor = $1 LIMIT 1", [$associatenumber]);
    return $v;
}

function rcb_academic_year($date = null)
{
    $t = $date ? strtotime($date) : time();
    $y = (int)date('Y', $t);
    return ((int)date('m', $t) <= 3) ? ($y - 1) . '-' . $y : $y . '-' . ($y + 1);
}

function rcb_date($v, $default = null)
{
    if ($v === null || $v === '') return $default;
    $t = strtotime((string)$v);
    return $t ? date('Y-m-d', $t) : $default;
}

function rcb_text($v, $max = 80)
{
    return mb_substr(trim((string)$v), 0, $max);
}

function rcb_branch_sql($col)
{
    return "COALESCE((SELECT ol.name FROM office_locations ol WHERE ol.id::text = $col OR ol.name = $col LIMIT 1), $col)";
}

/** Pull the Allocation Index + LWP tiles from the Feedforward data layer (same numbers as Feedforward / timesheet). */
function rcb_attendance_summary($assoc, $from, $to)
{
    global $con;
    $from = rcb_date($from, date('Y-m-01'));
    $to = rcb_date($to, date('Y-m-d'));
    if ($from > $to) [$from, $to] = [$to, $from];
    if ((strtotime($to) - strtotime($from)) > 400 * 86400) return ['error' => 'Please ask for a period of up to about one year.'];
    $groups = getFeedforwardData($con, $assoc, $from, $to);
    $out = ['associate' => $assoc, 'from' => $from, 'to' => $to];
    foreach ($groups as $g) foreach ($g['tiles'] as $t) {
        if ($t['key'] === 'allocation_index') {
            $out['allocation_index'] = $t['display'];
            $out['note'] = $t['description'];
            if (!empty($t['details']['rows'])) {
                $cols = $t['details']['columns'];
                $out['periods'] = array_map(fn($r) => array_combine($cols, array_map('strval', $r)), $t['details']['rows']);
            }
        }
        if ($t['key'] === 'lwp') $out['leave_without_pay_days'] = $t['display'];
    }
    return $out;
}

/* ------------------------------------------------------------------ tool registry */

function rcb_tools()
{
    global $associatenumber;
    $me = $associatenumber;
    $S = fn(array $props = [], array $required = []) => ['type' => 'OBJECT', 'properties' => (object)$props] + ($required ? ['required' => $required] : []);
    $str = fn($d) => ['type' => 'STRING', 'description' => $d];

    return [
        /* ===================== My HR self-service ===================== */
        'get_my_profile' => [
            'page' => 'hrms.php',
            'description' => "The user's own profile: name, designation, grade, engagement, work mode, shift, branch, supervisor, date of joining, contact details, access role and status.",
            'params' => $S(),
            'run' => function () use ($me) {
                return rcb_one("SELECT m.associatenumber, m.fullname, m.position AS designation, m.grade, m.engagement, m.job_type, m.class AS work_mode, m.shift,
                        " . rcb_branch_sql('m.basebranch') . " AS base_branch, m.doj AS date_of_joining, m.email, m.phone, m.role AS access_role, m.filterstatus AS status,
                        s.fullname AS supervisor_name, m.supervisor AS supervisor_id
                    FROM rssimyaccount_members m LEFT JOIN rssimyaccount_members s ON s.associatenumber = m.supervisor
                    WHERE m.associatenumber = $1", [$me]);
            },
        ],
        'get_my_leave_balance' => [
            'page' => 'leave.php',
            'description' => "The user's Sick Leave and Casual Leave balance for an academic year (April-March): allocated, adjusted, applied (not rejected) and balance. Same calculation as the Apply for Leave page.",
            'params' => $S(['academic_year' => $str('Academic year like 2025-2026. Default: current.')]),
            'run' => function ($a) use ($me) {
                $ly = preg_match('/^\d{4}-\d{4}$/', $a['academic_year'] ?? '') ? $a['academic_year'] : rcb_academic_year();
                $out = ['academic_year' => $ly];
                foreach (['Sick Leave', 'Casual Leave'] as $type) {
                    $r = rcb_one("SELECT
                            (SELECT COALESCE(SUM(allo_daycount),0) FROM leaveallocation WHERE allo_applicantid=$1 AND allo_leavetype=$2 AND allo_academicyear=$3) AS allocated,
                            (SELECT COALESCE(SUM(adj_day),0) FROM leaveadjustment WHERE adj_applicantid=$1 AND adj_leavetype=$2 AND adj_academicyear=$3) AS adjusted,
                            (SELECT COALESCE(SUM(days),0) FROM leavedb_leavedb WHERE applicantid=$1 AND typeofleave=$2 AND lyear=$3 AND (status<>'Rejected' OR status IS NULL)) AS applied", [$me, $type, $ly]);
                    $r['balance'] = (float)$r['allocated'] + (float)$r['adjusted'] - (float)$r['applied'];
                    $out[$type] = $r;
                }
                $out['lwp_days_applied'] = rcb_one("SELECT COALESCE(SUM(days),0) AS d FROM leavedb_leavedb WHERE applicantid=$1 AND typeofleave IN ('Leave Without Pay','Adjustment Leave') AND lyear=$2 AND (status<>'Rejected' OR status IS NULL)", [$me, $ly])['d'];
                return $out;
            },
        ],
        'get_my_leave_requests' => [
            'page' => 'leave.php',
            'description' => "The user's own leave applications (ID, dates, days, type, status, HR remarks) for an academic year, newest first.",
            'params' => $S(['academic_year' => $str('Academic year like 2025-2026. Default: current.'), 'status' => $str('Optional: Pending, Under review, Approved, Rejected')]),
            'run' => function ($a) use ($me) {
                $ly = preg_match('/^\d{4}-\d{4}$/', $a['academic_year'] ?? '') ? $a['academic_year'] : rcb_academic_year();
                $st = rcb_text($a['status'] ?? '', 20);
                return ['academic_year' => $ly, 'requests' => rcb_q("SELECT leaveid, fromdate, todate, days, typeofleave, COALESCE(status,'Pending') AS status, comment AS hr_remarks, timestamp::date AS applied_on
                    FROM leavedb_leavedb WHERE applicantid=$1 AND lyear=$2 AND ($3 = '' OR COALESCE(status,'Pending') ILIKE $3)
                    ORDER BY fromdate DESC LIMIT " . RCB_MAX_ROWS, [$me, $ly, $st])];
            },
        ],
        'get_my_attendance_summary' => [
            'page' => 'allocation.php',
            'description' => "The user's attendance for a date range: scheduled workdays, days worked, leave, absent days, missing punch-outs, Allocation Index (days worked as % of scheduled) by 4-month period, and LWP days. Same numbers as My Allocation / Feedforward.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default first day of this month'), 'to_date' => $str('YYYY-MM-DD, default today')]),
            'run' => fn($a) => rcb_attendance_summary($me, $a['from_date'] ?? null, $a['to_date'] ?? null),
        ],
        'get_my_punches' => [
            'page' => 'allocation.php',
            'description' => "The user's own punch records per day (first punch-in and last punch, count) for up to 31 days.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default 7 days ago'), 'to_date' => $str('YYYY-MM-DD, default today')]),
            'run' => function ($a) use ($me) {
                $to = rcb_date($a['to_date'] ?? null, date('Y-m-d'));
                $from = rcb_date($a['from_date'] ?? null, date('Y-m-d', strtotime($to . ' -6 days')));
                if ($from > $to) [$from, $to] = [$to, $from];
                if (strtotime($to) - strtotime($from) > 31 * 86400) $from = date('Y-m-d', strtotime($to . ' -30 days'));
                return ['from' => $from, 'to' => $to, 'days' => rcb_q("SELECT punch_in::date AS date, MIN(punch_in)::time(0) AS first_punch, MAX(punch_in)::time(0) AS last_punch, COUNT(*) AS punches
                    FROM attendance WHERE user_id=$1 AND punch_in::date BETWEEN $2 AND $3 GROUP BY 1 ORDER BY 1 DESC", [$me, $from, $to]),
                    'note' => 'Days without a row have no punch. Missed a punch? Raise an exception in Exception > Raise Exception.'];
            },
        ],
        'get_my_payslips' => [
            'page' => 'pay_details.php',
            'description' => "The user's own payslips for a year: month, days paid, gross pay, net pay, HR comment (same calculation as Pay Details).",
            'params' => $S(['year' => ['type' => 'INTEGER', 'description' => 'Calendar year, default current']]),
            'run' => function ($a) use ($me) {
                $y = (int)($a['year'] ?? 0) ?: (int)date('Y');
                $rows = rcb_q("SELECT e.payslip_entry_id, e.paymonth, e.payyear, e.dayspaid, e.comment, e.payslip_issued_on::date AS issued_on,
                        COALESCE(SUM(c.amount) FILTER (WHERE c.components='Earning' AND c.subcategory <> 'Bonus Payout'),0) AS gross_pay,
                        COALESCE(SUM(c.amount) FILTER (WHERE c.components='Earning'),0) - COALESCE(SUM(c.amount) FILTER (WHERE c.components='Deduction'),0) AS net_pay
                    FROM payslip_entry e LEFT JOIN payslip_component c ON c.payslip_entry_id = e.payslip_entry_id
                    WHERE e.employeeid=$1 AND e.payyear::int=$2 GROUP BY e.payslip_entry_id ORDER BY e.paymonth::int DESC", [$me, $y]);
                foreach ($rows as &$r) { $r['month'] = date('F', mktime(0, 0, 0, (int)$r['paymonth'], 1)); unset($r['payslip_entry_id']); }
                return ['year' => $y, 'payslips' => $rows, 'download' => 'My Services > My Document > Pay Details'];
            },
        ],
        'get_my_reimbursement_claims' => [
            'page' => 'reimbursement.php',
            'description' => "The user's own reimbursement claims: claim number, date, claim head, purpose, claimed and approved amount, status, transfer date, transaction ID, remarks.",
            'params' => $S(['status' => $str('Optional: Under review, Approved, Claim settled, Rejected'), 'policy_year' => $str('Optional, like 2025-2026')]),
            'run' => function ($a) use ($me) {
                $st = rcb_text($a['status'] ?? '', 20);
                $py = preg_match('/^\d{4}-\d{4}$/', $a['policy_year'] ?? '') ? $a['policy_year'] : '';
                $rows = rcb_q("SELECT reimbid AS claim_no, timestamp::date AS submitted_on, selectclaimheadfromthelistbelow AS claim_head, claimheaddetails AS purpose,
                        totalbillamount AS claimed, approvedamount AS approved, COALESCE(claimstatus,'Under review') AS status, transfereddate AS transfer_date, transactionid, mediremarks AS hr_remarks, year AS policy_year
                    FROM claim WHERE registrationid=$1 AND ($2='' OR COALESCE(claimstatus,'Under review') ILIKE $2) AND ($3='' OR year=$3)
                    ORDER BY timestamp DESC LIMIT " . RCB_MAX_ROWS, [$me, $st, $py]);
                return ['claims' => $rows, 'track' => 'Claims and Advances > Reimbursement > Track Your Claim'];
            },
        ],
        'get_my_goal_sheets' => [
            'page' => 'my_appraisal.php',
            'description' => "Goal sheets where the user is appraisee, and goal sheets waiting for the user's action as manager or reviewer: ID, type, year, period, status, IPF.",
            'params' => $S(['appraisal_year' => $str('Optional, like 2025-2026')]),
            'run' => function ($a) use ($me) {
                $yr = rcb_text($a['appraisal_year'] ?? '', 12);
                $status = "CASE WHEN ipf_process_closed_on IS NOT NULL THEN 'Closed'
                    WHEN ipf_response='accepted' THEN 'IPF accepted' WHEN ipf_response='rejected' THEN 'IPF rejected'
                    WHEN reviewer_response_complete='yes' THEN 'IPF released' WHEN manager_evaluation_complete='yes' THEN 'Reviewer assessment'
                    WHEN appraisee_response_complete='yes' THEN 'Manager evaluation' ELSE 'Self-assessment / continuous feedback' END";
                $mine = rcb_q("SELECT goalsheetid, appraisaltype, appraisalyear, effective_start_date, effective_end_date, $status AS status,
                        CASE WHEN reviewer_response_complete='yes' THEN ipf END AS ipf
                    FROM appraisee_response WHERE appraisee_associatenumber=$1 AND ($2='' OR appraisalyear=$2) ORDER BY goalsheet_created_on DESC LIMIT 10", [$me, $yr]);
                $todo = rcb_q("SELECT goalsheetid, appraisee_associatenumber AS appraisee,
                        CASE WHEN reviewer_associatenumber=$1 AND manager_evaluation_complete='yes' THEN 'Reviewer approval'
                             WHEN manager1_associatenumber=$1 THEN 'Immediate manager evaluation' ELSE 'Manager evaluation' END AS your_action
                    FROM appraisee_response WHERE ipf_process_closed_on IS NULL AND reviewer_response_complete IS DISTINCT FROM 'yes' AND (
                        (reviewer_associatenumber=$1 AND manager_evaluation_complete='yes')
                     OR (manager1_associatenumber=$1 AND appraisee_response_complete='yes' AND manager1_evaluation_complete IS DISTINCT FROM 'yes')
                     OR (manager_associatenumber=$1 AND appraisee_response_complete='yes' AND manager_evaluation_complete IS DISTINCT FROM 'yes'
                         AND (manager1_associatenumber IS NULL OR manager1_evaluation_complete='yes')))
                    LIMIT 15", [$me]);
                return ['as_appraisee' => $mine, 'waiting_for_you' => $todo, 'open' => 'Performance Management > My Appraisal'];
            },
        ],
        'get_my_certificates_and_gems' => [
            'page' => 'document.php',
            'description' => "Certificates/badges awarded to the user (latest first) and the user's gems balance (earned minus redeemed, rejected redemptions excluded).",
            'params' => $S(),
            'run' => function () use ($me) {
                $earned = (float)rcb_one("SELECT COALESCE(SUM(gems),0) AS g FROM certificate WHERE awarded_to_id=$1", [$me])['g'];
                $redeemed = (float)rcb_one("SELECT COALESCE(SUM(redeem_gems_point),0) AS g FROM gems WHERE user_id=$1 AND (reviewer_status IS NULL OR reviewer_status<>'Rejected')", [$me])['g'];
                return ['gems_earned' => $earned, 'gems_redeemed_or_pending' => $redeemed, 'gems_balance' => $earned - $redeemed, 'redeem_minimum' => 1000,
                    'certificates' => rcb_q("SELECT certificate_no, badge_name, issuedon::date AS issued_on, gems, comment FROM certificate WHERE awarded_to_id=$1 ORDER BY issuedon DESC LIMIT 15", [$me])];
            },
        ],
        'get_my_tickets' => [
            'page' => 'ticket_log.php',
            'description' => "Support tickets the user raised or that are assigned to the user, with latest status and assignee.",
            'params' => $S(['status' => $str('Optional: Open, In Progress, Resolved, Closed')]),
            'run' => function ($a) use ($me) {
                $st = rcb_text($a['status'] ?? '', 20);
                return ['tickets' => rcb_q("SELECT t.ticket_id, t.short_description, t.action AS type, t.category, t.severity, t.timestamp::date AS raised_on,
                        CASE WHEN t.raised_by=$1 THEN 'raised by you' ELSE 'assigned to you' END AS relation,
                        COALESCE(s.status,'Open') AS status, ma.fullname AS assigned_to
                    FROM support_ticket t
                    LEFT JOIN LATERAL (SELECT status FROM support_ticket_status x WHERE x.ticket_id=t.ticket_id ORDER BY timestamp DESC LIMIT 1) s ON true
                    LEFT JOIN LATERAL (SELECT assigned_to FROM support_ticket_assignment y WHERE y.ticket_id=t.ticket_id ORDER BY timestamp DESC LIMIT 1) a ON true
                    LEFT JOIN rssimyaccount_members ma ON ma.associatenumber=a.assigned_to
                    WHERE (t.raised_by=$1 OR EXISTS (SELECT 1 FROM support_ticket_assignment z WHERE z.ticket_id=t.ticket_id AND z.assigned_to=$1))
                      AND ($2='' OR COALESCE(s.status,'Open') ILIKE $2)
                    ORDER BY t.timestamp DESC LIMIT " . RCB_MAX_ROWS, [$me, $st])];
            },
        ],
        'get_my_courses' => [
            'page' => 'my_learning.php',
            'description' => "The user's iExplore courses: latest attempt, score, Completed/Incomplete, certificate Active/Expired and valid-until date (same as My Learnings).",
            'params' => $S(),
            'run' => function () use ($me) {
                return ['courses' => rcb_q("WITH la AS (SELECT courseid, MAX(timestamp) ts FROM wbt_status WHERE associatenumber=$1 GROUP BY courseid),
                        lp AS (SELECT ws.courseid, MAX(ws.timestamp) ts FROM wbt_status ws JOIN wbt w ON w.courseid=ws.courseid
                               WHERE ws.associatenumber=$1 AND ROUND(ws.f_score*100,2) >= w.passingmarks GROUP BY ws.courseid)
                    SELECT w.courseid, w.coursename, ws.timestamp::date AS latest_attempt, ROUND(ws.f_score*100,2) AS score,
                        CASE WHEN ROUND(ws.f_score*100,2) >= w.passingmarks THEN 'Completed' ELSE 'Incomplete' END AS status,
                        CASE WHEN lp.ts IS NULL THEN NULL WHEN lp.ts + (w.validity || ' years')::interval > NOW() THEN 'Active' ELSE 'Expired' END AS certificate,
                        (lp.ts + (w.validity || ' years')::interval)::date AS valid_until
                    FROM la JOIN wbt_status ws ON ws.associatenumber=$1 AND ws.courseid=la.courseid AND ws.timestamp=la.ts
                    JOIN wbt w ON w.courseid=la.courseid LEFT JOIN lp ON lp.courseid=la.courseid
                    ORDER BY ws.timestamp DESC LIMIT 40", [$me])];
            },
        ],
        'get_my_exception_requests' => [
            'page' => 'exception-portal.php',
            'description' => "The user's attendance exception requests (late entry, missed punch, early exit) with status and reviewer remarks.",
            'params' => $S(),
            'run' => fn() => ['requests' => rcb_q("SELECT id, exception_type, sub_exception_type, start_date_time, end_date_time, reason, submitted_on::date AS submitted_on, status, reviewer_remarks
                FROM exception_requests WHERE submitted_by=$1 ORDER BY submitted_on DESC LIMIT " . RCB_MAX_ROWS, [$me])],
        ],
        'get_my_assets' => [
            'page' => 'gps.php',
            'description' => "Assets currently tagged to the user (asset ID, name, quantity, type, status, last updated).",
            'params' => $S(),
            'run' => fn() => ['assets' => rcb_q("SELECT itemid AS asset_id, itemname AS name, quantity, itemtype AS type, asset_status AS status, lastupdatedon::date AS last_updated
                FROM gps WHERE taggedto=$1 ORDER BY asset_status, itemname LIMIT 50", [$me])],
        ],

        /* ===================== Team (supervisor / Admin) ===================== */
        'get_team_leave_requests' => [
            'page' => 'leave_approval.php',
            'check' => fn() => rcb_is_admin() || rcb_is_supervisor(),
            'description' => "Leave requests of the user's team (supervisors: their direct reports; Admin: everyone). Default: pending and under review.",
            'params' => $S(['status' => $str('Optional: Pending, Under review, Approved, Rejected. Default pending + under review'), 'academic_year' => $str('Optional, like 2025-2026')]),
            'run' => function ($a) use ($me) {
                $st = rcb_text($a['status'] ?? '', 20);
                $ly = preg_match('/^\d{4}-\d{4}$/', $a['academic_year'] ?? '') ? $a['academic_year'] : rcb_academic_year();
                $all = rcb_is_admin() ? 1 : 0;
                return ['scope' => $all ? 'all associates' : 'your team', 'requests' => rcb_q("SELECT l.leaveid, l.applicantid, m.fullname, l.fromdate, l.todate, l.days, l.typeofleave, COALESCE(l.status,'Pending') AS status
                    FROM leavedb_leavedb l JOIN rssimyaccount_members m ON m.associatenumber=l.applicantid
                    WHERE l.lyear=$1 AND m.filterstatus='Active' AND ($2=1 OR m.supervisor=$3)
                      AND (CASE WHEN $4='' THEN COALESCE(l.status,'Pending') IN ('Pending','Under review') ELSE COALESCE(l.status,'Pending') ILIKE $4 END)
                    ORDER BY l.fromdate DESC LIMIT " . RCB_MAX_ROWS, [$ly, $all, $me, $st]), 'approve_in' => 'Leave Management System > Leave Approval'];
            },
        ],
        'get_team_attendance_today' => [
            'page' => 'in_out_tracker.php',
            'check' => fn() => rcb_is_admin() || rcb_is_supervisor(),
            'description' => "Who in the user's team (Admin: all active associates, max 60) has punched in on a date, first/last punch, and who is on approved leave.",
            'params' => $S(['date' => $str('YYYY-MM-DD, default today')]),
            'run' => function ($a) use ($me) {
                $d = rcb_date($a['date'] ?? null, date('Y-m-d'));
                $all = rcb_is_admin() ? 1 : 0;
                return ['date' => $d, 'scope' => $all ? 'all active associates' : 'your team', 'people' => rcb_q("SELECT m.associatenumber, m.fullname,
                        MIN(at.punch_in)::time(0) AS first_punch, CASE WHEN COUNT(at.*)>1 THEN MAX(at.punch_in)::time(0) END AS last_punch,
                        EXISTS (SELECT 1 FROM leavedb_leavedb l WHERE l.applicantid=m.associatenumber AND l.status='Approved' AND $1::date BETWEEN l.fromdate AND l.todate) AS on_leave
                    FROM rssimyaccount_members m LEFT JOIN attendance at ON at.user_id=m.associatenumber AND at.punch_in::date=$1::date
                    WHERE m.filterstatus='Active' AND ($2=1 OR m.supervisor=$3)
                    GROUP BY m.associatenumber, m.fullname ORDER BY first_punch NULLS LAST, m.fullname LIMIT 60", [$d, $all, $me])];
            },
        ],
        'get_associate_attendance_summary' => [
            'page' => 'allocation.php',
            'check' => fn() => rcb_is_admin() || rcb_is_supervisor(),
            'description' => "Attendance summary (Allocation Index, scheduled/worked days, leave, absent, LWP) for one associate. Supervisors: only their direct reports. Admin: anyone.",
            'params' => $S(['associate_id' => $str('Associate number'), 'from_date' => $str('YYYY-MM-DD'), 'to_date' => $str('YYYY-MM-DD')], ['associate_id']),
            'run' => function ($a) use ($me) {
                $id = strtoupper(rcb_text($a['associate_id'] ?? '', 20));
                if (!rcb_is_admin() && !rcb_one("SELECT 1 AS x FROM rssimyaccount_members WHERE associatenumber=$1 AND supervisor=$2", [$id, $me])) {
                    return ['error' => 'not_authorized', 'message' => 'You can only see attendance of your own team members.'];
                }
                return rcb_attendance_summary($id, $a['from_date'] ?? null, $a['to_date'] ?? null);
            },
        ],

        /* ===================== Students & fees ===================== */
        'find_students' => [
            'page' => 'student.php',
            'description' => "Search students by name or student ID: class, category, status, branch, admission date, guardian and contact.",
            'params' => $S(['query' => $str('Student name (part) or student ID'), 'status' => $str('Optional: Active / Inactive')], ['query']),
            'run' => function ($a) {
                $q = rcb_text($a['query'] ?? '', 60);
                if (mb_strlen($q) < 2) return ['error' => 'Please give at least 2 characters of the name or the student ID.'];
                $st = rcb_text($a['status'] ?? '', 20);
                return ['students' => rcb_q("SELECT student_id, studentname, class, category, filterstatus AS status, " . rcb_branch_sql('preferredbranch') . " AS branch, doa AS admission_date, guardiansname, contact
                    FROM rssimyprofile_student WHERE (student_id ILIKE $1 OR studentname ILIKE '%' || $1 || '%') AND ($2='' OR filterstatus ILIKE $2)
                    ORDER BY (student_id ILIKE $1) DESC, studentname LIMIT 20", [$q, $st])];
            },
        ],
        'get_student_fee_payments' => [
            'page' => 'fee_payments_report.php',
            'description' => "Fee payments recorded for one student (month, academic year, category, amount, payment type, date).",
            'params' => $S(['student_id' => $str('Student ID'), 'academic_year' => $str('Optional, like 2025-2026')], ['student_id']),
            'run' => function ($a) {
                $id = rcb_text($a['student_id'] ?? '', 30);
                $ly = rcb_text($a['academic_year'] ?? '', 12);
                $rows = rcb_q("SELECT fp.collection_date::date AS date, fp.academic_year, fp.month, fc.category_name AS category, fp.amount, fp.payment_type, fp.transaction_id, m.fullname AS collected_by
                    FROM fee_payments fp LEFT JOIN fee_categories fc ON fc.id=fp.category_id LEFT JOIN rssimyaccount_members m ON m.associatenumber=fp.collected_by
                    WHERE fp.student_id=$1 AND ($2='' OR fp.academic_year=$2) ORDER BY fp.collection_date DESC LIMIT 40", [$id, $ly]);
                $student = rcb_one("SELECT studentname, class, filterstatus AS status FROM rssimyprofile_student WHERE student_id=$1", [$id]);
                return ['student' => $student, 'payments' => $rows, 'total' => array_sum(array_column($rows, 'amount')),
                    'note' => 'Monthly dues and concessions are calculated in Fee Portal > Fee Collection.'];
            },
        ],
        'get_fee_collection_summary' => [
            'page' => 'fee_payments_report.php',
            'description' => "Total fee collected between two dates, split by category and payment type.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default first day of this month'), 'to_date' => $str('YYYY-MM-DD, default today')]),
            'run' => function ($a) {
                $to = rcb_date($a['to_date'] ?? null, date('Y-m-d'));
                $from = rcb_date($a['from_date'] ?? null, date('Y-m-01'));
                $base = "FROM fee_payments fp LEFT JOIN fee_categories fc ON fc.id=fp.category_id WHERE fp.collection_date::date BETWEEN $1 AND $2";
                return ['from' => $from, 'to' => $to,
                    'total' => rcb_one("SELECT COALESCE(SUM(fp.amount),0) AS amount, COUNT(*) AS payments $base", [$from, $to]),
                    'by_category' => rcb_q("SELECT COALESCE(fc.category_name,'Other') AS category, SUM(fp.amount) AS amount, COUNT(*) AS payments $base GROUP BY 1 ORDER BY 2 DESC", [$from, $to]),
                    'by_payment_type' => rcb_q("SELECT COALESCE(fp.payment_type,'-') AS payment_type, SUM(fp.amount) AS amount $base GROUP BY 1 ORDER BY 2 DESC", [$from, $to])];
            },
        ],

        /* ===================== Stock, eMart, assets ===================== */
        'get_stock_levels' => [
            'page' => 'stock_management.php',
            'description' => "Current stock in hand per item and unit (received minus distributed), optionally filtered by item name.",
            'params' => $S(['item' => $str('Optional item name (part)')]),
            'run' => function ($a) {
                $q = rcb_text($a['item'] ?? '', 60);
                return ['items' => rcb_q("SELECT i.item_id, i.item_name, i.category, u.unit_name,
                        COALESCE((SELECT SUM(quantity_received) FROM stock_add WHERE item_id=i.item_id AND unit_id=u.unit_id),0)
                      - COALESCE((SELECT SUM(quantity_distributed) FROM stock_out WHERE item_distributed=i.item_id AND unit=u.unit_id),0) AS in_stock
                    FROM stock_item i JOIN stock_item_unit u ON EXISTS (SELECT 1 FROM stock_add sa WHERE sa.item_id=i.item_id AND sa.unit_id=u.unit_id)
                    WHERE i.is_active = true AND ($1='' OR i.item_name ILIKE '%' || $1 || '%') ORDER BY i.item_name LIMIT 40", [$q])];
            },
        ],
        'get_emart_sales_summary' => [
            'page' => 'emart_orders.php',
            'description' => "eMart orders between two dates: number of orders, total amount, split by payment mode, and the latest orders.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default first day of this month'), 'to_date' => $str('YYYY-MM-DD, default today')]),
            'run' => function ($a) {
                $to = rcb_date($a['to_date'] ?? null, date('Y-m-d'));
                $from = rcb_date($a['from_date'] ?? null, date('Y-m-01'));
                $w = "FROM emart_orders WHERE order_date::date BETWEEN $1 AND $2";
                return ['from' => $from, 'to' => $to,
                    'total' => rcb_one("SELECT COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS amount $w", [$from, $to]),
                    'by_payment_mode' => rcb_q("SELECT COALESCE(payment_mode,'-') AS payment_mode, COUNT(*) AS orders, SUM(total_amount) AS amount $w GROUP BY 1 ORDER BY 3 DESC", [$from, $to]),
                    'latest' => rcb_q("SELECT order_number, order_date::date AS date, total_amount, payment_mode $w ORDER BY order_date DESC LIMIT 10", [$from, $to])];
            },
        ],
        'search_assets' => [
            'page' => 'asset-management.php',
            'description' => "Search assets by asset ID or name: quantity, type, status and who it is tagged to.",
            'params' => $S(['query' => $str('Asset ID or name (part)')], ['query']),
            'run' => function ($a) {
                $q = rcb_text($a['query'] ?? '', 60);
                if (mb_strlen($q) < 2) return ['error' => 'Please give at least 2 characters.'];
                return ['assets' => rcb_q("SELECT g.itemid AS asset_id, g.itemname AS name, g.quantity, g.itemtype AS type, g.asset_status AS status, g.taggedto, m.fullname AS tagged_to_name, g.lastupdatedon::date AS last_updated
                    FROM gps g LEFT JOIN rssimyaccount_members m ON m.associatenumber=g.taggedto
                    WHERE g.itemid::text ILIKE $1 OR g.itemname ILIKE '%' || $1 || '%' ORDER BY g.itemname LIMIT 30", [$q])];
            },
        ],

        /* ===================== Donations ===================== */
        'get_donation_summary' => [
            'page' => 'donationinfo_admin.php',
            'description' => "Donations received between two dates (same data as Work > Donation): approved total by currency, month-by-month totals, amount still under review, and the latest donations. Use from_date/to_date for periods like 'last 5 months'.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default start of the current financial year (1 April)'), 'to_date' => $str('YYYY-MM-DD, default today')]),
            'run' => function ($a) {
                $to = rcb_date($a['to_date'] ?? null, date('Y-m-d'));
                $fyStart = ((int)date('m') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
                $from = rcb_date($a['from_date'] ?? null, $fyStart);
                if ($from > $to) [$from, $to] = [$to, $from];
                $w = "FROM donation_paymentdata pd WHERE pd.timestamp::date BETWEEN $1 AND $2";
                return ['from' => $from, 'to' => $to,
                    'approved_total' => rcb_q("SELECT COALESCE(pd.currency,'INR') AS currency, SUM(pd.amount) AS amount, COUNT(*) AS donations $w AND pd.status='Approved' GROUP BY 1 ORDER BY 2 DESC", [$from, $to]),
                    'approved_by_month' => rcb_q("SELECT TO_CHAR(DATE_TRUNC('month', pd.timestamp), 'Mon YYYY') AS month, COALESCE(pd.currency,'INR') AS currency, SUM(pd.amount) AS amount, COUNT(*) AS donations
                        $w AND pd.status='Approved' GROUP BY DATE_TRUNC('month', pd.timestamp), 2 ORDER BY DATE_TRUNC('month', pd.timestamp)", [$from, $to]),
                    'not_yet_approved' => rcb_q("SELECT COALESCE(pd.status,'Under review') AS status, COALESCE(pd.currency,'INR') AS currency, SUM(pd.amount) AS amount, COUNT(*) AS donations
                        $w AND pd.status IS DISTINCT FROM 'Approved' GROUP BY 1, 2", [$from, $to]),
                    'latest' => rcb_q("SELECT pd.donationid, pd.timestamp::date AS date, ud.fullname AS donor, pd.currency, pd.amount, pd.modeofpayment AS mode, COALESCE(pd.status,'Under review') AS status
                        FROM donation_paymentdata pd LEFT JOIN donation_userdata ud ON ud.tel = pd.tel
                        WHERE pd.timestamp::date BETWEEN $1 AND $2 ORDER BY pd.timestamp DESC LIMIT 10", [$from, $to]),
                    'note' => 'Totals count only Approved donations, as on the Donation page.'];
            },
        ],

        /* ===================== Admin / HR reports ===================== */
        'get_headcount' => [
            'page' => 'faculty.php',
            'description' => "Number of active associates, grouped by engagement, designation or branch.",
            'params' => $S(['group_by' => ['type' => 'STRING', 'enum' => ['engagement', 'designation', 'branch'], 'description' => 'Grouping, default engagement']]),
            'run' => function ($a) {
                $col = ['engagement' => 'engagement', 'designation' => 'position', 'branch' => rcb_branch_sql('basebranch')][$a['group_by'] ?? 'engagement'] ?? 'engagement';
                return ['total_active' => rcb_one("SELECT COUNT(*) AS n FROM rssimyaccount_members WHERE filterstatus='Active'")['n'],
                    'groups' => rcb_q("SELECT COALESCE($col, '-') AS name, COUNT(*) AS count FROM rssimyaccount_members WHERE filterstatus='Active' GROUP BY 1 ORDER BY 2 DESC LIMIT 40")];
            },
        ],
        'find_associates' => [
            'page' => 'faculty.php',
            'description' => "Search associates by name or associate number: designation, engagement, status, branch, supervisor, joining date, email and phone.",
            'params' => $S(['query' => $str('Name (part) or associate number'), 'status' => $str('Optional: Active / Inactive')], ['query']),
            'run' => function ($a) {
                $q = rcb_text($a['query'] ?? '', 60);
                if (mb_strlen($q) < 2) return ['error' => 'Please give at least 2 characters.'];
                $st = rcb_text($a['status'] ?? '', 20);
                return ['associates' => rcb_q("SELECT m.associatenumber, m.fullname, m.position AS designation, m.engagement, m.filterstatus AS status, " . rcb_branch_sql('m.basebranch') . " AS branch,
                        s.fullname AS supervisor, m.doj AS date_of_joining, m.email, m.phone
                    FROM rssimyaccount_members m LEFT JOIN rssimyaccount_members s ON s.associatenumber=m.supervisor
                    WHERE (m.associatenumber ILIKE $1 OR m.fullname ILIKE '%' || $1 || '%') AND ($2='' OR m.filterstatus ILIKE $2)
                    ORDER BY (m.associatenumber ILIKE $1) DESC, m.fullname LIMIT 20", [$q, $st])];
            },
        ],
        'get_pending_approvals' => [
            'page' => 'home.php',
            'check' => fn() => rcb_is_admin() || rcb_is_supervisor(),
            'description' => "Counts of items waiting for approval that the user can act on: leave, reimbursement claims, attendance exceptions, profile change requests, open tickets.",
            'params' => $S(),
            'run' => function () use ($me) {
                $out = [];
                if (rcb_can_open('leave_approval.php')) {
                    $out['leave_requests'] = rcb_one("SELECT COUNT(*) AS n FROM leavedb_leavedb l JOIN rssimyaccount_members m ON m.associatenumber=l.applicantid
                        WHERE COALESCE(l.status,'Pending') IN ('Pending','Under review') AND m.filterstatus='Active' AND ($1=1 OR m.supervisor=$2)", [rcb_is_admin() ? 1 : 0, $me])['n'];
                }
                if (rcb_is_admin()) {
                    if (rcb_can_open('reimbursementstatus.php')) $out['reimbursement_claims_under_review'] = rcb_one("SELECT COUNT(*) AS n FROM claim WHERE claimstatus IS NULL OR claimstatus IN ('Under review','Approved')")['n'];
                    if (rcb_can_open('exception_admin.php')) $out['attendance_exceptions'] = rcb_one("SELECT COUNT(*) AS n FROM exception_requests WHERE status IN ('Pending','Under review')")['n'];
                    if (rcb_can_open('hrms_worklist.php')) $out['profile_change_requests'] = rcb_one("SELECT COUNT(*) AS n FROM (SELECT DISTINCT ON (associatenumber, fieldname) reviewer_status FROM hrms_workflow ORDER BY associatenumber, fieldname, workflow_id DESC) x WHERE reviewer_status='Pending'")['n'];
                    if (rcb_can_open('ticket_log.php')) $out['open_tickets'] = rcb_one("SELECT COUNT(*) AS n FROM support_ticket t LEFT JOIN LATERAL (SELECT status FROM support_ticket_status s WHERE s.ticket_id=t.ticket_id ORDER BY timestamp DESC LIMIT 1) s ON true WHERE COALESCE(s.status,'Open') IN ('Open','In Progress')")['n'];
                }
                return $out ?: ['message' => 'Nothing to approve that you have access to.'];
            },
        ],

        /* ===================== Calendar, schedule, notices, policies ===================== */
        'get_holidays' => [
            'page' => 'home.php',
            'description' => "Holidays between two dates (name, date, flexi/public, location). Default: the rest of this year.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default today'), 'to_date' => $str('YYYY-MM-DD, default 31 Dec this year')]),
            'run' => function ($a) {
                $from = rcb_date($a['from_date'] ?? null, date('Y-m-d'));
                $to = rcb_date($a['to_date'] ?? null, date('Y-12-31'));
                return ['from' => $from, 'to' => $to, 'holidays' => rcb_q("SELECT h.holiday_date AS date, TO_CHAR(h.holiday_date,'Dy') AS day, h.holiday_name AS name, h.is_flexi AS flexi, h.is_public AS public, COALESCE(ol.name,'All locations') AS location
                    FROM holidays h LEFT JOIN office_locations ol ON ol.id::text = h.location::text WHERE h.holiday_date BETWEEN $1 AND $2 ORDER BY h.holiday_date LIMIT 60", [$from, $to])];
            },
        ],
        'get_my_schedule' => [
            'page' => 'home.php',
            'description' => "The user's current work schedule (working days with reporting and exit times) and upcoming closing duties.",
            'params' => $S(),
            'run' => function () use ($me) {
                $sched = rcb_q("SELECT DISTINCT ON (workday) workday, reporting_time, exit_time, start_date, end_date FROM associate_schedule_v2
                    WHERE associate_number=$1 AND start_date <= CURRENT_DATE AND (end_date IS NULL OR end_date >= CURRENT_DATE) ORDER BY workday, start_date DESC", [$me]);
                $order = ['Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6, 'Sun' => 7];
                usort($sched, fn($x, $y) => ($order[$x['workday']] ?? 9) <=> ($order[$y['workday']] ?? 9));
                try { $duty = rcb_q("SELECT date FROM closure_assign WHERE assigned_to=$1 AND date >= CURRENT_DATE ORDER BY date LIMIT 10", [$me]); } catch (Throwable $e) { $duty = []; }
                return ['schedule' => $sched ?: 'No active schedule found. Please contact your supervisor.', 'upcoming_closing_duty' => array_column($duty, 'date')];
            },
        ],
        'get_announcements' => [
            'page' => 'ams.php',
            'description' => "Latest announcements/notices (date, reference, subject, category, issued by), optionally filtered by a word.",
            'params' => $S(['search' => $str('Optional word in the subject')]),
            'run' => function ($a) {
                $q = rcb_text($a['search'] ?? '', 60);
                return ['notices' => rcb_q("SELECT n.date, n.refnumber, n.subject, n.category, m.fullname AS issued_by FROM notice n LEFT JOIN rssimyaccount_members m ON m.associatenumber = n.issuedby
                    WHERE ($1 = '' OR n.subject ILIKE '%' || $1 || '%') ORDER BY n.date DESC LIMIT 10", [$q]), 'see' => 'Work > Announcement'];
            },
        ],
        'search_policies' => [
            'page' => 'resourcehub.php',
            'description' => "Search company policies/documents in the Resource Hub by name (policy name, type, remarks, issued on, document link).",
            'params' => $S(['query' => $str('Word in the policy name, e.g. leave, travel, POSH. Empty = latest')]),
            'run' => function ($a) {
                $q = rcb_text($a['query'] ?? '', 60);
                $rows = rcb_q("SELECT policyid, policytype AS category, policyname, remarks, issuedon::date AS issued_on, policydoc AS document FROM policy
                    WHERE ($1 = '' OR policyname ILIKE '%' || $1 || '%' OR remarks ILIKE '%' || $1 || '%') ORDER BY issuedon DESC LIMIT 15", [$q]);
                foreach ($rows as &$r) if (!preg_match('#^https://#i', (string)$r['document'])) unset($r['document']);
                return ['policies' => $rows, 'open' => 'My Services > Resource Hub'];
            },
        ],

        /* ===================== Claims, rewards, library ===================== */
        'get_third_party_payments' => [
            'page' => 'third_party_submission.php',
            'description' => "Vendor (third party) payment requests: totals submitted/paid/unpaid and the latest requests with status. Users with Third Party Payment Processing access see all requests; others only their own.",
            'params' => $S(['status' => $str('Optional status filter, e.g. Pending, Approved, Paid, Rejected, Closed'), 'academic_year' => $str('Optional, like 2025-2026')]),
            'run' => function ($a) use ($me) {
                $all = rcb_can_open('third_party_processing.php') ? 1 : 0;
                $st = rcb_text($a['status'] ?? '', 20);
                $ay = rcb_text($a['academic_year'] ?? '', 12);
                $w = "FROM third_party_payments tp LEFT JOIN third_party_vendors v ON v.vendor_id = tp.vendor_id WHERE ($1=1 OR tp.submitted_by=$2) AND ($3='' OR tp.status ILIKE $3) AND ($4='' OR tp.academic_year=$4)";
                $p = [$all, $me, $st, $ay];
                return ['scope' => $all ? 'all requests' : 'your requests',
                    'totals' => rcb_one("SELECT COUNT(*) AS requests, COALESCE(SUM(CASE WHEN tp.status <> 'Rejected' THEN tp.amount END),0) AS submitted,
                        COALESCE(SUM(CASE WHEN tp.payment_status='Success' AND tp.status IN ('Paid','Closed') THEN tp.amount END),0) AS paid $w", $p),
                    'latest' => rcb_q("SELECT tp.request_number, tp.submission_date::date AS submitted_on, v.vendor_name, tp.invoice_number, tp.amount, tp.category, tp.purpose, tp.status, tp.payment_status, tp.payment_date
                        $w ORDER BY tp.submission_date DESC LIMIT 15", $p)];
            },
        ],
        'get_my_gems_orders' => [
            'page' => 'my-orders.php',
            'description' => "The user's Gems Mart orders: product, quantity, points, status (Pending, Shipped, Delivered, Refunded) and remarks.",
            'params' => $S(),
            'run' => fn() => ['orders' => rcb_q("SELECT o.id AS order_id, o.order_date::date AS date, p.name AS product, oi.quantity, oi.product_points AS points, oi.status, oi.remarks
                FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id WHERE o.order_by=$1 ORDER BY o.order_date DESC LIMIT 20", [$me])],
        ],
        'search_library_books' => [
            'page' => 'books.php',
            'description' => "Search the library (IRC) catalogue by title, author or category: copies available, location. Also lists books the user has borrowed or requested with due dates.",
            'params' => $S(['query' => $str('Title, author or category (part). Empty = only my books')]),
            'run' => function ($a) use ($me) {
                $q = rcb_text($a['query'] ?? '', 60);
                $books = $q === '' ? [] : rcb_q("SELECT book_id, title, author, category, available_copies, total_copies, location FROM books
                    WHERE title ILIKE '%' || $1 || '%' OR author ILIKE '%' || $1 || '%' OR category ILIKE '%' || $1 || '%' ORDER BY title LIMIT 20", [$q]);
                $mine = rcb_q("SELECT b.title, o.status, o.order_date::date AS requested_on, o.issue_date, o.due_date, o.return_date, o.fine_amount
                    FROM book_orders o JOIN books b ON b.book_id = o.book_id WHERE o.user_id=$1 ORDER BY o.order_date DESC LIMIT 10", [$me]);
                return ['books' => $books, 'my_books' => $mine];
            },
        ],

        /* ===================== Students: concessions ===================== */
        'get_student_concessions' => [
            'page' => 'concession_list.php',
            'description' => "Fee concessions for a student (category, effective from/until, created by), or the latest concessions if no student ID is given.",
            'params' => $S(['student_id' => $str('Optional student ID')]),
            'run' => function ($a) {
                $id = rcb_text($a['student_id'] ?? '', 30);
                return ['concessions' => rcb_q("SELECT sc.student_id, s.studentname, s.class, sc.concession_category, sc.effective_from, COALESCE(sc.effective_until::text,'Indefinite') AS effective_until, u.fullname AS created_by
                    FROM student_concessions sc JOIN rssimyprofile_student s ON s.student_id = sc.student_id LEFT JOIN rssimyaccount_members u ON u.associatenumber = sc.created_by
                    WHERE ($1 = '' OR sc.student_id = $1) ORDER BY sc.created_at DESC LIMIT 20", [$id])];
            },
        ],

        /* ===================== Community, recruitment, admin ===================== */
        'get_appointments' => [
            'page' => 'appointments.php',
            'description' => "Appointments on a date or date range: time, purpose, status, remarks, with counts by status.",
            'params' => $S(['from_date' => $str('YYYY-MM-DD, default today'), 'to_date' => $str('YYYY-MM-DD, default same as from_date')]),
            'run' => function ($a) {
                $from = rcb_date($a['from_date'] ?? null, date('Y-m-d'));
                $to = rcb_date($a['to_date'] ?? null, $from);
                return ['from' => $from, 'to' => $to,
                    'by_status' => rcb_q("SELECT COALESCE(status,'-') AS status, COUNT(*) AS count FROM appointments WHERE appointment_date BETWEEN $1 AND $2 GROUP BY 1", [$from, $to]),
                    'appointments' => rcb_q("SELECT id, appointment_date AS date, appointment_time AS time, appointment_for AS purpose, status, remarks FROM appointments
                        WHERE appointment_date BETWEEN $1 AND $2 ORDER BY appointment_date, appointment_time LIMIT 30", [$from, $to])];
            },
        ],
        'search_contact_directory' => [
            'page' => 'contact-directory.php',
            'description' => "Find a contact: vendors/partners in the Contact Directory (name, contact person, number, department) and active associates (name, designation, phone, email).",
            'params' => $S(['query' => $str('Name, department or designation (part)')], ['query']),
            'run' => function ($a) {
                $q = rcb_text($a['query'] ?? '', 60);
                if (mb_strlen($q) < 2) return ['error' => 'Please give at least 2 characters.'];
                try {
                    $vendors = rcb_q("SELECT vendor_name, contact_person, contact_number, department, notes FROM vendor_directory
                        WHERE vendor_name ILIKE '%' || $1 || '%' OR contact_person ILIKE '%' || $1 || '%' OR department ILIKE '%' || $1 || '%' ORDER BY vendor_name LIMIT 15", [$q]);
                } catch (Throwable $e) { $vendors = []; }
                $people = rcb_q("SELECT fullname, position AS designation, phone, email FROM rssimyaccount_members WHERE filterstatus='Active'
                    AND (fullname ILIKE '%' || $1 || '%' OR position ILIKE '%' || $1 || '%') ORDER BY fullname LIMIT 15", [$q]);
                return ['directory' => $vendors, 'associates' => $people];
            },
        ],
        'get_login_activity' => [
            'page' => 'userlog.php',
            'description' => "Recent portal log-ins (time, IP address) for an associate, or the latest log-ins across the portal.",
            'params' => $S(['associate_id' => $str('Optional associate number')]),
            'run' => function ($a) {
                $id = strtoupper(rcb_text($a['associate_id'] ?? '', 20));
                return ['logins' => rcb_q("SELECT l.username AS associate_id, m.fullname, l.logintime, l.ipaddress FROM userlog_member l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.username
                    WHERE ($1 = '' OR l.username = $1) ORDER BY l.logintime DESC LIMIT 20", [$id])];
            },
        ],
        'get_job_seekers_summary' => [
            'page' => 'job_seekers.php',
            'description' => "Job seeker records (Job Assistance): counts by status and the latest records (name, education, skills, status, date). Contact details are not shown in chat.",
            'params' => $S(['status' => $str('Optional: Active / Inactive')]),
            'run' => function ($a) {
                $st = rcb_text($a['status'] ?? '', 20);
                return ['by_status' => rcb_q("SELECT COALESCE(status,'-') AS status, COUNT(*) AS count FROM job_seeker_data GROUP BY 1 ORDER BY 2 DESC"),
                    'latest' => rcb_q("SELECT js.name, el.name AS education, js.skills, js.status, js.created_at::date AS added_on FROM job_seeker_data js LEFT JOIN education_levels el ON el.id = js.education
                        WHERE ($1 = '' OR js.status ILIKE $1) ORDER BY js.created_at DESC LIMIT 15", [$st])];
            },
        ],
        'get_talent_pool_summary' => [
            'page' => 'talent_pool.php',
            'description' => "Recruitment applications (Talent Pool / Interview Central): counts by application status for an academic year and the latest applications (number, name, post, status, applied on).",
            'params' => $S(['academic_year' => $str('Optional, like 2025-2026. Default current')]),
            'run' => function ($a) {
                $ay = preg_match('/^\d{4}-\d{4}$/', $a['academic_year'] ?? '') ? $a['academic_year'] : rcb_academic_year();
                [$y1, $y2] = explode('-', $ay);
                $p = ["$y1-04-01", "$y2-03-31"];
                return ['academic_year' => $ay,
                    'by_status' => rcb_q("SELECT COALESCE(application_status,'-') AS status, COUNT(*) AS count FROM signup WHERE timestamp::date BETWEEN $1 AND $2 GROUP BY 1 ORDER BY 2 DESC", $p),
                    'latest' => rcb_q("SELECT application_number, applicant_name, post_select AS post, association, application_status AS status, timestamp::date AS applied_on FROM signup
                        WHERE timestamp::date BETWEEN $1 AND $2 ORDER BY timestamp DESC LIMIT 15", $p)];
            },
        ],

        /* ===================== Portal guide ===================== */
        'get_page_guide' => [
            'page' => 'home.php',
            'description' => "Step-by-step guide for a portal page (where it is in the menu, what it is for, fields, buttons). Use it for any 'how do I' or 'where is' question. Only pages from the user's page list can be opened.",
            'params' => $S(['page' => $str('Page file name from the page list, e.g. reimbursement.php')], ['page']),
            'run' => function ($a) {
                $p = basename(strtok(rcb_text($a['page'] ?? '', 80), '?'));
                if (!preg_match('/^[a-z0-9_\-]+\.php$/', $p)) return ['error' => 'Unknown page.'];
                if (!rcb_can_open($p)) return ['error' => 'not_authorized', 'message' => 'The user does not have access to this page.'];
                return rcb_page_guide($p) ?: ['error' => 'No guide for this page.'];
            },
        ],
    ];
}

/** Tools this user may use: page access + extra check. Includes the prepare_* actions (chatbot_actions.php). */
function rcb_allowed_tools()
{
    $out = [];
    if (function_exists('rcb_action_tools')) {
        $defs = rcb_action_defs();
        foreach (rcb_action_tools() as $name => $t) {
            if (!rcb_can_open($defs[$t['action']]['page'])) continue;
            $act = $t['action'];
            $out[$name] = ['page' => $defs[$act]['page'], 'description' => $t['description'], 'params' => $t['params'],
                'run' => fn($a) => rcb_action_prepare($act, $a)];
        }
    }
    foreach (rcb_tools() as $name => $t) {
        try {
            if (!rcb_can_open($t['page'])) continue;
            if (isset($t['check']) && !($t['check'])()) continue;
            $out[$name] = $t;
        } catch (Throwable $e) {
            error_log("chatbot tool check $name: " . $e->getMessage());
        }
    }
    return $out;
}

/** Run one tool (re-checks access; never trusts the model). */
function rcb_run_tool($name, $args, array $allowed)
{
    if (!isset($allowed[$name])) {
        return ['error' => 'not_authorized', 'message' => 'The user does not have access to this information.'];
    }
    try {
        $res = ($allowed[$name]['run'])(is_array($args) ? $args : []);
        return $res ?? ['result' => 'No data found.'];
    } catch (Throwable $e) {
        error_log("chatbot tool $name failed: " . $e->getMessage());
        return ['error' => 'lookup_failed', 'message' => 'This information could not be loaded right now.'];
    }
}
