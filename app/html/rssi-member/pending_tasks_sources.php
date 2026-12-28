<?php
/**
 * PENDING TASKS REGISTRY (header bell)
 * =====================================================================
 * Every kind of task someone may have to act on is ONE entry below.
 * The bell, its list and the assistant's "what is waiting for my approval?" all read from here.
 *
 * HOW TO ADD A NEW WORKFLOW
 * ---------------------------------------------------------------------
 * Copy one entry and change:
 *   'label'   Group title shown in the list, e.g. 'Leave requests'.
 *   'icon'    Bootstrap icon name (https://icons.getbootstrap.com), e.g. 'bi-calendar-check'.
 *   'page'    The page the click opens, where the action is done. Who can see the task depends on access to THIS page
 *             (no access = not part of their KRA), so it must be the same page as in 'open'.
 *   'assigned' => true   when every row is addressed to the logged-in user (their team, their ticket, their card).
 *             Leave it out for shared queues (e.g. profile changes, posts to review): then only roles that are given
 *             the page in the Access Panel see the tasks; a page open to everyone shows its queue to Admin only.
 *   'allow'   Optional extra rule: fn($me) => true/false. $me = ['id','role','position','is_admin','is_supervisor'].
 *   'sql'     Query returning ONE ROW PER PENDING TASK with these columns:
 *               id          unique id of the request (text)
 *               title       first line, e.g. the person's name
 *               subtitle    second line, e.g. "Sick Leave, 10 Dec - 11 Dec"
 *               created_at  when it was submitted (used to mark new items and to sort)
 *             Parameters you can use: $1 = logged-in associate number, $2 = 1 if Admin else 0.
 *             Keep the rows to what THIS user can act on (e.g. "supervisor = $1" for team items).
 *             If the rule depends on role/position, 'sql' can be fn($me) => "SELECT ..." (see 'hygiene').
 *   'rows'    Instead of 'sql', when the list is worked out in PHP: fn($me) => [['id','title','subtitle','created_at','when'?], ...]
 *             (see 'my_attendance'). 'pin' => true keeps the group at the top of the bell.
 *   'open'    Where a click goes: fn($row) => ['url' => 'page.php?x=..'] for a link,
 *             or ['url' => 'page.php', 'post' => ['field' => 'value']] when the page filters with a form.
 * That's all: no other file needs changing. If a query fails (e.g. a column name differs), that group is
 * skipped and the error goes to the PHP error log; the rest of the bell keeps working.
 * =====================================================================
 */

function pt_sources()
{
    return [

        /* ---------------- My attendance: my own days that need attention this month ---------------- */
        'my_attendance' => [
            'label' => 'Your attendance needs attention',
            'icon'  => 'bi-calendar-x',
            'page'  => 'exception-portal.php',   // where most of these are fixed
            'assigned' => true,
            'pin'   => true,
            'rows'  => function ($me) {
                global $con;
                require_once __DIR__ . '/attendance_alerts.php';
                $rows = [];
                foreach (att_my_open_items($con, $me['id']) as $it) {
                    if (!$it['open']) continue;   // the bell lists only what can still be fixed with an exception
                    $rows[] = [
                        'id'         => $it['date'] . '-' . $it['key'],
                        'title'      => date('D, j M', strtotime($it['date'])) . ': ' . $it['label'],
                        'subtitle'   => ($it['exc_type'] ? 'Raise a ' . strtolower($it['exc_type']) . ' exception' . ($it['leave'] ? ' or apply for leave' : '') : 'Apply for leave')
                                        . ' by ' . date('j M', strtotime($it['deadline'])),
                        'created_at' => date('Y-m-d 00:00:00', strtotime($it['date'] . ' +1 day')),
                        'when'       => att_left_text($it['days_left']),
                        'leave'      => $it['leave'] && !$it['exc_type'],
                    ];
                }
                return $rows;
            },
            'open'  => fn($r) => ['url' => !empty($r['leave']) ? 'leave.php' : 'exception-portal.php'],
        ],

        /* ---------------- Leave requests: supervisors (their team) and Admin (everyone) ---------------- */
        'leave' => [
            'label' => 'Leave requests',
            'icon'  => 'bi-calendar2-check',
            'page'  => 'leave_approval.php',
            'assigned' => true,
            'allow' => fn($me) => $me['is_admin'] || $me['is_supervisor'],
            'sql'   => "SELECT l.leaveid AS id, m.fullname || ' (' || l.applicantid || ')' AS title,
                            l.typeofleave || ', ' || TO_CHAR(l.fromdate, 'DD Mon') || CASE WHEN l.todate <> l.fromdate THEN ' - ' || TO_CHAR(l.todate, 'DD Mon') ELSE '' END
                              || ' (' || l.days || ' day' || CASE WHEN l.days = 1 THEN '' ELSE 's' END || ')' AS subtitle,
                            l.timestamp AS created_at
                        FROM leavedb_leavedb l JOIN rssimyaccount_members m ON m.associatenumber = l.applicantid
                        WHERE COALESCE(l.status, 'Pending') IN ('Pending', 'Under review') AND m.filterstatus = 'Active'
                          AND l.applicantid <> $1   -- nobody reviews their own leave (same rule as leave_approval.php)
                          AND ($2 = 1 OR m.supervisor = $1)",
            'open'  => fn($r) => ['url' => 'leave_approval.php', 'post' => ['leave_id' => $r['id'], 'enable_leave_id' => '1']],
        ],

        /* ---------------- Attendance exceptions: Admin ---------------- */
        'exception' => [
            'label' => 'Attendance exceptions',
            'icon'  => 'bi-clock-history',
            'page'  => 'exception_admin.php',
            'allow' => fn($me) => $me['is_admin'],
            'sql'   => "SELECT e.id::text AS id, COALESCE(m.fullname, e.submitted_by) || ' (' || e.submitted_by || ')' AS title,
                            INITCAP(REPLACE(e.sub_exception_type, '-', ' ')) || ', ' || TO_CHAR(COALESCE(e.start_date_time, e.end_date_time), 'DD Mon HH12:MI AM') AS subtitle,
                            e.submitted_on AS created_at,
                            CASE WHEN EXTRACT(MONTH FROM e.submitted_on) >= 4 THEN EXTRACT(YEAR FROM e.submitted_on)::int || '-' || (EXTRACT(YEAR FROM e.submitted_on)::int + 1)
                                 ELSE (EXTRACT(YEAR FROM e.submitted_on)::int - 1) || '-' || EXTRACT(YEAR FROM e.submitted_on)::int END AS lyear
                        FROM exception_requests e LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.submitted_by
                        WHERE e.status IN ('Pending', 'Under review')",
            'open'  => fn($r) => ['url' => 'exception_admin.php', 'post' => ['exception_id' => $r['id'], 'lyear' => $r['lyear']]],
        ],

        /* ---------------- Reimbursement claims to process: Admin ---------------- */
        'claim' => [
            'label' => 'Reimbursement claims',
            'icon'  => 'bi-receipt',
            'page'  => 'reimbursementstatus.php',
            'allow' => fn($me) => $me['is_admin'],
            'sql'   => "SELECT c.reimbid AS id, COALESCE(m.fullname, c.registrationid) || ' (' || c.registrationid || ')' AS title,
                            COALESCE(c.selectclaimheadfromthelistbelow, 'Claim') || ', Rs ' || COALESCE(c.totalbillamount::text, '-') || ' - '
                              || CASE WHEN c.claimstatus = 'Claim settled' THEN 'Settled, add closed-on date' ELSE COALESCE(c.claimstatus, 'Under review') END AS subtitle,
                            c.timestamp AS created_at
                        FROM claim c LEFT JOIN rssimyaccount_members m ON m.associatenumber = c.registrationid
                        WHERE c.claimstatus IS NULL OR c.claimstatus IN ('Under review', 'Review', 'In progress', 'Approved')
                           OR (c.claimstatus = 'Claim settled' AND NULLIF(c.closedon::text, '') IS NULL)",
            'open'  => fn($r) => ['url' => 'reimbursementstatus.php?source=work', 'post' => ['reimbid' => $r['id'], 'get_id' => 'ALL']],
        ],

        /* ---------------- Associate profile change requests: HRMS Worklist (associates tab) ---------------- */
        'profile' => [
            'label' => 'Profile change requests',
            'icon'  => 'bi-person-lines-fill',
            'page'  => 'hrms_worklist.php',
            'sql'   => "SELECT w.workflow_id::text AS id, COALESCE(m.fullname, w.associatenumber) || ' (' || w.associatenumber || ')' AS title,
                            'Change of ' || REPLACE(w.fieldname, '_', ' ') AS subtitle, w.submission_timestamp AS created_at
                        FROM hrms_workflow w LEFT JOIN rssimyaccount_members m ON m.associatenumber = w.associatenumber
                        WHERE w.reviewer_status = 'Pending'
                          AND w.workflow_id = (SELECT MAX(x.workflow_id) FROM hrms_workflow x WHERE x.associatenumber = w.associatenumber AND x.fieldname = w.fieldname)",
            'open'  => fn($r) => ['url' => 'hrms_worklist.php?tab=hrms'],
        ],

        /* ---------------- Student profile change requests: HRMS Worklist (students tab) ---------------- */
        'student_profile' => [
            'label' => 'Student profile changes',
            'icon'  => 'bi-person-vcard',
            'page'  => 'hrms_worklist.php',
            'sql'   => "SELECT w.workflow_id::text AS id, COALESCE(s.studentname, w.student_id) || ' (' || w.student_id || ')' AS title,
                            'Change of ' || REPLACE(w.field_name, '_', ' ') || COALESCE(' - by ' || a.fullname, '') AS subtitle, w.submission_timestamp AS created_at
                        FROM student_profile_update_workflow w
                        LEFT JOIN rssimyprofile_student s ON s.student_id = w.student_id
                        LEFT JOIN rssimyaccount_members a ON a.associatenumber = w.submitted_by
                        WHERE w.reviewer_status = 'Pending'",
            'open'  => fn($r) => ['url' => 'hrms_worklist.php?tab=student'],
        ],

        /* ---------------- Support tickets assigned to me ---------------- */
        'ticket' => [
            'label' => 'Tickets assigned to you',
            'icon'  => 'bi-life-preserver',
            'page'  => 'ticket-dashboard.php',
            'assigned' => true,
            'sql'   => "SELECT t.ticket_id AS id, t.short_description AS title,
                            COALESCE(t.severity, '') || ' - ' || COALESCE(s.status, 'Open') || ' - raised by ' || COALESCE(rb.fullname, t.raised_by) AS subtitle,
                            COALESCE(a.timestamp, t.timestamp) AS created_at
                        FROM support_ticket t
                        JOIN LATERAL (SELECT assigned_to, timestamp FROM support_ticket_assignment x WHERE x.ticket_id = t.ticket_id ORDER BY timestamp DESC LIMIT 1) a ON a.assigned_to = $1
                        LEFT JOIN LATERAL (SELECT status FROM support_ticket_status y WHERE y.ticket_id = t.ticket_id ORDER BY timestamp DESC LIMIT 1) s ON true
                        LEFT JOIN rssimyaccount_members rb ON rb.associatenumber = t.raised_by
                        WHERE COALESCE(s.status, 'Open') IN ('Open', 'In Progress')",
            'open'  => fn($r) => ['url' => 'ticket-dashboard.php?ticket_id=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Goal sheets: my evaluation / approval / IPF response ---------------- */
        'goalsheet' => [
            'label' => 'Goal sheets',
            'icon'  => 'bi-bullseye',
            'page'  => 'my_appraisal.php',
            'assigned' => true,
            'sql'   => "SELECT g.goalsheetid AS id, COALESCE(m.fullname, g.appraisee_associatenumber) || ' - ' || g.appraisaltype || ' ' || g.appraisalyear AS title,
                            x.todo AS subtitle, x.since AS created_at, x.page
                        FROM appraisee_response g
                        LEFT JOIN rssimyaccount_members m ON m.associatenumber = g.appraisee_associatenumber
                        CROSS JOIN LATERAL (VALUES
                            (CASE WHEN g.manager1_associatenumber = $1 AND g.appraisee_response_complete = 'yes' AND g.manager1_evaluation_complete IS DISTINCT FROM 'yes'
                                  THEN 'Your evaluation (immediate manager)' END, g.goalsheet_submitted_on, 'manager_response.php'),
                            (CASE WHEN g.manager_associatenumber = $1 AND g.appraisee_response_complete = 'yes' AND g.manager_evaluation_complete IS DISTINCT FROM 'yes'
                                   AND (g.manager1_associatenumber IS NULL OR g.manager1_evaluation_complete = 'yes') THEN 'Your evaluation (manager)' END, g.goalsheet_submitted_on, 'manager_response.php'),
                            (CASE WHEN g.reviewer_associatenumber = $1 AND g.manager_evaluation_complete = 'yes' AND g.reviewer_response_complete IS DISTINCT FROM 'yes'
                                  THEN 'Your approval (reviewer)' END, g.goalsheet_submitted_on, 'reviewer_response.php'),
                            (CASE WHEN g.appraisee_associatenumber = $1 AND g.reviewer_response_complete = 'yes' AND g.ipf_response IS NULL
                                  THEN 'IPF released - share discussion feedback, then accept or reject' END, g.goalsheet_reviewed_on, 'appraisee_response.php'),
                            (CASE WHEN g.appraisee_associatenumber = $1 AND g.appraisee_response_complete IS DISTINCT FROM 'yes'
                                   AND CURRENT_DATE >= g.effective_end_date - 30 THEN 'Submit your self-assessment' END, (g.effective_end_date - 30)::timestamp, 'appraisee_response.php')
                        ) AS x(todo, since, page)
                        WHERE x.todo IS NOT NULL AND g.ipf_process_closed_on IS NULL",
            'open'  => fn($r) => ['url' => $r['page'] . '?goalsheetid=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Vendor (third party) payments to process ---------------- */
        'vendor_payment' => [
            'label' => 'Vendor payment requests',
            'icon'  => 'bi-bank',
            'page'  => 'third_party_processing.php',
            'sql'   => "SELECT tp.request_number AS id, COALESCE(v.vendor_name, 'Vendor') || ' - Rs ' || tp.amount AS title,
                            COALESCE(tp.purpose, tp.category, '') || ' - ' || COALESCE(tp.status, 'Pending') AS subtitle, tp.submission_date AS created_at, tp.academic_year
                        FROM third_party_payments tp LEFT JOIN third_party_vendors v ON v.vendor_id = tp.vendor_id
                        WHERE COALESCE(tp.status, 'Pending') IN ('Pending', 'Approved')",
            'open'  => fn($r) => ['url' => 'third_party_processing.php?request_number=' . rawurlencode($r['id']) . '&academic_year=' . rawurlencode((string)$r['academic_year'])],
        ],

        /* ---------------- Gems redemption requests: Admin ---------------- */
        'gems' => [
            'label' => 'Gems redemptions',
            'icon'  => 'bi-gem',
            'page'  => 'redeem_gems.php',
            'allow' => fn($me) => $me['is_admin'],
            'sql'   => "SELECT g.redeem_id AS id, COALESCE(m.fullname, g.user_id) || ' (' || g.user_id || ')' AS title,
                            g.redeem_gems_point || ' gems as ' || COALESCE(g.redeem_type, '-') AS subtitle, g.requested_on AS created_at
                        FROM gems g LEFT JOIN rssimyaccount_members m ON m.associatenumber = g.user_id
                        WHERE g.reviewer_status IS NULL OR g.reviewer_status = 'Under review'",
            'open'  => fn($r) => ['url' => 'redeem_gems.php?redeem_id=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Posts waiting for review (Post Worklist) ---------------- */
        'post' => [
            'label' => 'Posts to review',
            'icon'  => 'bi-megaphone',
            'page'  => 'post_worklist.php',
            'sql'   => "SELECT e.event_id::text AS id, COALESCE(m.fullname, e.created_by) || ' (' || e.created_by || ')' AS title,
                            'Post waiting for review' AS subtitle, e.created_at
                        FROM events e LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.created_by
                        WHERE e.review_status IS NULL",
            'open'  => fn($r) => ['url' => 'post_worklist.php'],
        ],

        /* ---------------- External course results to verify (iExplore Worklist) ---------------- */
        'iexplore' => [
            'label' => 'Course results to verify',
            'icon'  => 'bi-mortarboard',
            'page'  => 'iexplore_worklist.php',
            'sql'   => "SELECT x.id::text AS id, COALESCE(m.fullname, x.associate_number) || ' (' || x.associate_number || ')' AS title,
                            'Course ' || x.course_id AS subtitle, x.submission_time AS created_at
                        FROM (SELECT e.*, ROW_NUMBER() OVER (PARTITION BY e.course_id, e.associate_number ORDER BY e.submission_time DESC) rn FROM external_exam_scores e) x
                        LEFT JOIN rssimyaccount_members m ON m.associatenumber = x.associate_number
                        WHERE x.rn = 1 AND (x.status IS NULL OR x.status = 'pending')",
            'open'  => fn($r) => ['url' => 'iexplore_worklist.php'],
        ],

        /* ---------------- Donations to verify: Admin (Donation Portal) ---------------- */
        'donation' => [
            'label' => 'Donations to verify',
            'icon'  => 'bi-cash-coin',
            'page'  => 'donationinfo_admin.php',
            'allow' => fn($me) => $me['is_admin'],
            'sql'   => "SELECT pd.donationid AS id, COALESCE(ud.fullname, pd.tel) || ' - ' || COALESCE(pd.currency, 'INR') || ' ' || pd.amount AS title,
                            COALESCE(pd.status, 'Not reviewed') || COALESCE(' - Txn ' || pd.transactionid, '') AS subtitle,
                            NULLIF(pd.timestamp::text, '')::timestamp AS created_at,
                            CASE WHEN EXTRACT(MONTH FROM pd.timestamp) >= 4 THEN EXTRACT(YEAR FROM pd.timestamp)::int || '-' || (EXTRACT(YEAR FROM pd.timestamp)::int + 1)
                                 ELSE (EXTRACT(YEAR FROM pd.timestamp)::int - 1) || '-' || EXTRACT(YEAR FROM pd.timestamp)::int END AS fyear
                        FROM donation_paymentdata pd LEFT JOIN donation_userdata ud ON ud.tel = pd.tel
                        WHERE pd.status IS NULL OR pd.status NOT IN ('Approved', 'Rejected')",
            'open'  => fn($r) => ['url' => 'donationinfo_admin.php', 'post' => ['searchField' => $r['id'], 'get_fyear' => $r['fyear']]],
        ],

        /* ---------------- Student registration pending (Process Hub > Student Registration) ---------------- */
        'student_registration' => [
            'label' => 'Student registration pending',
            'icon'  => 'bi-person-plus',
            'page'  => 'admission_admin.php',
            'sql'   => "SELECT s.student_id AS id, COALESCE(s.studentname, s.student_id) || ' (' || s.student_id || ')' AS title,
                            'Registration incomplete' || COALESCE(' - ' || NULLIF(s.preferredbranch, ''), '') AS subtitle,
                            NULLIF(s.doa::text, '')::timestamp AS created_at
                        FROM rssimyprofile_student s
                        WHERE s.photourl IS NULL AND (s.filterstatus IS NULL OR s.filterstatus = 'Active')",
            'open'  => fn($r) => ['url' => 'admission_admin.php?student_id=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Onboarding / exit pending (Process Hub) ---------------- */
        'onboarding' => [
            'label' => 'Onboarding pending',
            'icon'  => 'bi-box-arrow-in-right',
            'page'  => 'onboarding.php',
            'sql'   => "SELECT o.onboarding_associate_id AS id, COALESCE(m.fullname, o.onboarding_associate_id) || ' (' || o.onboarding_associate_id || ')' AS title,
                            'Onboarding not completed' AS subtitle, NULLIF(o.onboard_initiated_on::text, '')::timestamp AS created_at
                        FROM onboarding o LEFT JOIN rssimyaccount_members m ON m.associatenumber = o.onboarding_associate_id
                        WHERE o.onboarding_flag IS NULL",
            'open'  => fn($r) => ['url' => 'onboarding.php?associate-number=' . rawurlencode($r['id'])],
        ],
        'exit' => [
            'label' => 'Exit process pending',
            'icon'  => 'bi-box-arrow-right',
            'page'  => 'exit.php',
            'sql'   => "SELECT x.exit_associate_id AS id, COALESCE(m.fullname, x.exit_associate_id) || ' (' || x.exit_associate_id || ')' AS title,
                            'Exit not completed' AS subtitle, NULLIF(x.exit_initiated_on::text, '')::timestamp AS created_at
                        FROM associate_exit x LEFT JOIN rssimyaccount_members m ON m.associatenumber = x.exit_associate_id
                        WHERE x.exit_flag IS NULL",
            'open'  => fn($r) => ['url' => 'exit.php?associate-number=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Goal sheet PDF copies requested by appraisees (goalsheet_copy_approval.php) ---------------- */
        'goalsheet_copy' => [
            'label' => 'Goal sheet copy requests',
            'icon'  => 'bi-file-earmark-pdf',
            'page'  => 'goalsheet_copy_approval.php',
            'sql'   => "SELECT r.id::text AS id, COALESCE(m.fullname, r.requested_by) || ' (' || r.requested_by || ')' AS title,
                            'Goal sheet ' || r.goalsheetid || COALESCE(' · ' || g.appraisaltype || ' ' || g.appraisalyear, '') AS subtitle,
                            r.requested_on AS created_at
                        FROM goalsheet_copy_requests r
                        LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.requested_by
                        LEFT JOIN appraisee_response g ON g.goalsheetid = r.goalsheetid
                        WHERE r.status = 'Pending'",
            'open'  => fn($r) => ['url' => 'goalsheet_copy_approval.php?id=' . (int)$r['id']],
        ],

        /* ---------------- Documents to verify: Admin (Archive Approval), one item per document ---------------- */
        'archive' => [
            'label' => 'Documents to verify',
            'icon'  => 'bi-file-earmark-check',
            'page'  => 'archive_approval.php',
            'allow' => fn($me) => $me['is_admin'],
            'sql'   => "SELECT a.doc_id::text AS id, COALESCE(rm.fullname, a.uploaded_for) || ' (' || a.uploaded_for || ')' AS title,
                            CASE WHEN a.file_name IN ('additional_certificate', 'additional_doc') AND COALESCE(a.certificate_name, '') <> ''
                                 THEN a.certificate_name ELSE INITCAP(REPLACE(a.file_name, '_', ' ')) END AS subtitle,
                            NULLIF(a.uploaded_on::text, '')::timestamp AS created_at
                        FROM archive a
                        JOIN LATERAL (SELECT fullname FROM rssimyaccount_members m
                                      WHERE a.uploaded_for = m.associatenumber OR a.uploaded_for = m.applicationnumber LIMIT 1) rm ON true
                        WHERE a.verification_status IS NULL
                          -- same rule as da_waiting_sql() in doc_archive_util.php: associates only (application documents are
                          -- checked in the application review), newest copy of each document (repeat documents: same name)
                          AND EXISTS (SELECT 1 FROM rssimyaccount_members dm WHERE dm.associatenumber = a.uploaded_for)
                          AND ((a.file_name IN ('additional_certificate', 'additional_doc', 'previous_employment_information')
                                AND LOWER(TRIM(COALESCE(a.certificate_name, ''))) IN ('', 'other'))
                               OR NOT EXISTS (SELECT 1 FROM archive sub
                                              WHERE sub.uploaded_for = a.uploaded_for AND sub.file_name = a.file_name
                                                AND (a.file_name NOT IN ('additional_certificate', 'additional_doc', 'previous_employment_information')
                                                     OR LOWER(TRIM(COALESCE(sub.certificate_name, ''))) = LOWER(TRIM(COALESCE(a.certificate_name, ''))))
                                                AND (COALESCE(sub.uploaded_on, '-infinity') > COALESCE(a.uploaded_on, '-infinity')
                                                     OR (COALESCE(sub.uploaded_on, '-infinity') = COALESCE(a.uploaded_on, '-infinity') AND sub.doc_id > a.doc_id))))",
            'open'  => fn($r) => ['url' => 'archive_approval.php?doc_id=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Facility hygiene approvals: level 1 Assistant Teacher, level 2 Offline Manager, level 3 Admin ---------------- */
        'hygiene' => [
            'label' => 'Facility hygiene approvals',
            'icon'  => 'bi-droplet-half',
            'page'  => 'facility-hygiene-monitoring.php',
            'assigned' => true,
            'allow' => fn($me) => $me['position'] === 'Assistant Teacher' || $me['role'] === 'Offline Manager' || $me['is_admin'],
            // sql may also be a function of $me when the rule depends on role or position
            'sql'   => function ($me) {
                $steps = [];
                if ($me['position'] === 'Assistant Teacher') $steps[] = "(wc.current_status = 'SUBMITTED' AND wc.level1_approver IS NULL)";
                if ($me['role'] === 'Offline Manager')      $steps[] = "(wc.current_status = 'LEVEL1_APPROVED' AND wc.level2_approver IS NULL)";
                if ($me['is_admin'])                         $steps[] = "(wc.current_status = 'LEVEL2_APPROVED' AND wc.level3_approver IS NULL)";
                return "SELECT wc.id::text AS id, COALESCE(wc.washroom_location::text, 'Washroom') || ' - ' || TO_CHAR(wc.cleaning_date, 'DD Mon') AS title,
                            CASE wc.current_status WHEN 'SUBMITTED' THEN 'Level 1 approval' WHEN 'LEVEL1_APPROVED' THEN 'Level 2 approval' ELSE 'Final approval' END
                              || COALESCE(' - cleaned by ' || a.fullname, '') AS subtitle,
                            CASE wc.current_status WHEN 'LEVEL1_APPROVED' THEN wc.level1_approval_date WHEN 'LEVEL2_APPROVED' THEN wc.level2_approval_date
                                 ELSE wc.cleaning_date::timestamp END AS created_at,
                            CASE wc.current_status WHEN 'SUBMITTED' THEN 'pending' WHEN 'LEVEL1_APPROVED' THEN 'level1' ELSE 'level2' END AS tab
                        FROM washroom_cleaning wc LEFT JOIN rssimyaccount_members a ON a.associatenumber = wc.cleaner_id
                        WHERE " . ($steps ? implode(' OR ', $steps) : 'false');
            },
            'open'  => fn($r) => ['url' => 'facility-hygiene-monitoring.php?tab=' . $r['tab']],
        ],

        /* ---------------- Holistic progress cards I have to prepare (class teacher) ---------------- */
        'holistic' => [
            'label' => 'Holistic cards to prepare',
            'icon'  => 'bi-clipboard2-heart',
            'page'  => 'holistic_card_edit.php',
            'assigned' => true,
            'sql'   => "SELECT hc.id::text AS id, COALESCE(s.studentname, hc.student_id) || ' (' || hc.student_id || ')' AS title,
                            hc.exam_type || ' ' || hc.academic_year || COALESCE(' · ' || hc.class, '') || ' · ' || CASE hc.status WHEN 'Draft' THEN 'draft saved' ELSE 'not started' END AS subtitle,
                            COALESCE(hc.unlocked_on, hc.assigned_on) AS created_at
                        FROM holistic_cards hc LEFT JOIN rssimyprofile_student s ON s.student_id = hc.student_id
                        WHERE hc.teacher_id = $1 AND hc.status <> 'Submitted'",
            'open'  => fn($r) => ['url' => 'holistic_card_edit.php?id=' . (int)$r['id']],
        ],

        /* ---------------- Interviews I have to take: assigned in applicant_profile.php to me, or to my role ----------------
           signup.tech_interviewer / hr_interviewer hold an associate number or 'role:<Role>' (migrations/interviewer_assignment.sql).
           Interviews nobody was assigned to go to Admin. The item goes away once the assessment is submitted, or the applicant is marked no-show / not completed / cancelled.
           "Incomplete" interviews (util/interview_outcome.php) stay here until someone sets a new date. */
        'tech_interview' => [
            'label' => 'Technical interviews to take',
            'icon'  => 'bi-clipboard-check',
            'page'  => 'technical_interview.php',
            'assigned' => true,
            'sql'   => "SELECT s.application_number AS id, s.applicant_name || ' (' || s.application_number || ')' AS title,
                            CASE WHEN s.application_status = 'Technical Interview Incomplete' THEN 'Technical interview · incomplete, needs a new date'
                                 ELSE 'Technical interview · ' || TO_CHAR(s.tech_interview_schedule::timestamp, 'DD Mon, HH12:MI AM') END
                              || CASE WHEN s.tech_interviewer LIKE 'role:%' THEN ' · for ' || SUBSTRING(s.tech_interviewer FROM 6) WHEN COALESCE(s.tech_interviewer, '') = '' THEN ' · not assigned' ELSE '' END AS subtitle,
                            s.tech_interview_schedule::timestamp AS created_at
                        FROM signup s
                        JOIN rssimyaccount_members me ON me.associatenumber = $1
                        WHERE s.application_status IN ('Technical Interview Scheduled', 'Technical Interview Incomplete') AND s.tech_interview_schedule IS NOT NULL AND COALESCE(s.is_active, true)
                          AND (s.tech_interviewer = me.associatenumber OR s.tech_interviewer = 'role:' || me.role
                               OR (COALESCE(s.tech_interviewer, '') = '' AND me.role = 'Admin'))   -- not assigned: Admin
                          AND NOT EXISTS (SELECT 1 FROM interview i WHERE i.application_number = s.application_number)",
            'open'  => fn($r) => ['url' => 'technical_interview.php?applicationNumber_verify=' . rawurlencode($r['id'])],
        ],
        'hr_interview' => [
            'label' => 'HR interviews to take',
            'icon'  => 'bi-people',
            'page'  => 'hr_interview.php',
            'assigned' => true,
            'sql'   => "SELECT s.application_number AS id, s.applicant_name || ' (' || s.application_number || ')' AS title,
                            CASE WHEN s.application_status = 'On Hold' THEN 'HR interview · on hold' WHEN s.application_status = 'HR Interview Incomplete' THEN 'HR interview · incomplete, needs a new date' ELSE 'HR interview · ' || TO_CHAR(s.hr_interview_schedule::timestamp, 'DD Mon, HH12:MI AM') END
                              || CASE WHEN s.hr_interviewer LIKE 'role:%' THEN ' · for ' || SUBSTRING(s.hr_interviewer FROM 6) WHEN COALESCE(s.hr_interviewer, '') = '' THEN ' · not assigned' ELSE '' END AS subtitle,
                            s.hr_interview_schedule::timestamp AS created_at
                        FROM signup s
                        JOIN rssimyaccount_members me ON me.associatenumber = $1
                        WHERE s.application_status IN ('HR Interview Scheduled', 'HR Interview Incomplete', 'On Hold') AND s.hr_interview_schedule IS NOT NULL
                          AND COALESCE(s.is_active, true)
                          AND (s.hr_interviewer = me.associatenumber OR s.hr_interviewer = 'role:' || me.role
                               OR (COALESCE(s.hr_interviewer, '') = '' AND me.role = 'Admin'))   -- not assigned: Admin
                          AND NOT EXISTS (SELECT 1 FROM hr_interview h WHERE h.application_number = s.application_number
                                          AND COALESCE(h.hr_interview_status, '') <> 'On Hold')",
            'open'  => fn($r) => ['url' => 'hr_interview.php?applicationNumber_verify=' . rawurlencode($r['id'])],
        ],

        /* ---------------- Year transition: students still to move to next session's class (one row per centre) ---------------- */
        'year_transition' => [
            'label' => 'Year transition before the Annual result',
            'icon'  => 'bi-arrow-up-right-circle',
            'page'  => 'year_transition.php',
            'pin'   => true,
            'allow' => fn($me) => $me['is_admin'] || $me['role'] === 'Offline Manager',
            'rows'  => function ($me) {
                global $con;
                require_once __DIR__ . '/../../util/year_transition.php';
                $a = yt_alert($con);
                if (!$a) return [];
                $ns = substr($a['target']['to'], 0, 4) . '–' . substr($a['target']['to'], -2);
                $rows = [];
                foreach ($a['centres'] as $loc => $c) {
                    if (!$c['pending']) continue;
                    $rows[] = [
                        'id'         => 'yt-' . $a['target']['to'] . '-' . $loc,
                        'title'      => $c['name'] . ': ' . $c['pending'] . ' student' . ($c['pending'] === 1 ? '' : 's') . ' to move to ' . $ns,
                        'subtitle'   => $a['publish'] ? 'Before the Annual result on ' . date('j M', strtotime($a['publish'])) : 'Before the Annual result is published',
                        'created_at' => date('Y-m-d 00:00:00', strtotime($a['target']['start'] . ' -100 days')),
                        'when'       => $a['days_to_publish'] !== null && $a['days_to_publish'] >= 0 ? $a['days_to_publish'] . 'd left' : '',
                        'loc'        => $loc,
                    ];
                }
                return $rows;
            },
            'open'  => fn($r) => ['url' => 'year_transition.php?location=' . rawurlencode((string) $r['loc'])],
        ],
    ];
}
