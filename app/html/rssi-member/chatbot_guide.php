<?php
/**
 * Portal assistant: how-to knowledge.
 * - chatbot_guide_auto.php : one entry per page, generated from the page's own labels/fields/buttons.
 * - $RCB_MANUAL below       : hand-written, step-by-step guides for the common processes (edit freely).
 * The assistant only ever sees entries for pages the user is allowed to open.
 */

function rcb_manual_guides()
{
    return [
        'reimbursement.php' => <<<TXT
How to apply for a reimbursement (Claims and Advances > Reimbursement):
1. Make sure your reimbursement bank account is on file first: My Services > My Document > My Bank Details, choose Account Nature "Reimbursement Account", enter account number (twice), bank name, IFSC, account holder name and upload the first page of your passbook. The Reimbursement page shows the account it will pay into on the right.
2. Open Claims and Advances > Reimbursement.
3. Claim head: pick the category (Business Meeting Expenses, Client Entertainment, Communication Expenses, Conference and Training Courses, IT Peripherals, Local Conveyance, Marketing Expenses, Office Expense, Professional Membership, Shift Working / Extended Hours, Staff Welfare, Student Welfare, Visa & Passport Expenses).
4. Claim head details: write the purpose of the expenditure.
5. Bill no: enter the bill number(s); separate several with commas.
6. Currency (INR) and the total Amount.
7. Documents: upload the bill(s) (one file; photos are compressed automatically).
8. Tick the declaration and click Submit. You get a claim number on screen.
After submitting: track it with "Track Your Claim" (Reimbursement Status). Status moves from Under review to Approved (with the approved amount) and then Claim settled (with transaction ID and transfer date), or Rejected with HR remarks. Claims are grouped by policy year (April to March).
TXT,
        'reimbursementstatus.php' => <<<TXT
Reimbursement Status (open it from Reimbursement > Track Your Claim): lists your claims for the selected policy year with claim number, purpose, claimed amount, approved amount, transfer date and status (Under review, Approved, Claim settled, Rejected). Click Details on a claim to see processing information and HR remarks. Approvers (Admin) open it from Work > Reimbursement Approval to update status, approved amount, transaction ID and transfer date.
TXT,
        'leave.php' => <<<TXT
How to apply for leave (My Services > Apply for Leave):
1. Choose Start Date and End Date (tick Half day for a half day and pick the shift half).
2. Types of Leave: Sick Leave, Casual Leave, Leave Without Pay (not for interns) or Adjustment Leave (interns only). Sick/Casual are disabled when your balance is not enough.
3. Casual Leave can only be applied for future dates; for today or past dates use Sick Leave or Leave Without Pay.
4. For sick leave longer than 2 days, attach the medical documents and tick the confirmation.
5. Add remarks and Submit. You get a Leave ID. You cannot mix Sick and Casual leave on the same half day.
Your current balance and total credits are shown on the page. Balance = leave allocated + adjustments - leave applied (rejected leave is not counted), for the academic year April to March.
See past requests and their status (Pending, Under review, Approved, Rejected, with HR remarks) under "My Leave Record" in Quick Links. Your supervisor or Admin approves leave in Leave Management System > Leave Approval.
TXT,
        'my_leave.php' => 'My Leave Record (Apply for Leave > Quick Links > My Leave Record): every leave you applied for in the chosen academic year with Leave ID, dates, days, type, status and HR remarks.',
        'leave_approval.php' => 'Leave Approval (Leave Management System > Leave Approval): supervisors see their team members\' leave, Admin sees everyone. Filter by academic year, status or type, use Table or Calendar view, open a request to approve/reject with remarks, or tick several and use Bulk Review.',
        'exception-portal.php' => <<<TXT
How to raise an attendance exception (Exception > Raise Exception):
1. Exception Type: Entry or Exit.
2. Sub type: Late Entry or Missed Entry (Missed Punch In) for Entry; Early Exit or Missed Exit (Missed Punch Out) for Exit.
3. Enter the date and time, write the reason, and Submit. You get an exception ID.
Requests start as Pending and are reviewed (Approved / Rejected with remarks) by Admin in Exception > Exception Dashboard.
TXT,
        'create_ticket.php' => <<<TXT
How to raise a support ticket (Support 360 > Create Ticket):
1. Select Action: Create Support Ticket, Raise Incident, Memo or Escalation.
2. Pick the Category (the list depends on the action) and Severity (Low, Medium, High, Critical).
3. Write a short description and a detailed description; for incidents/memos/escalations you can tag associates or students.
4. Optionally upload a file, then Submit. You get a Ticket ID.
Follow it in Support 360 > Ticket Log (statuses: Open, In Progress, Resolved, Closed).
TXT,
        'ticket_log.php' => 'Ticket Log (Support 360 > Ticket Log): tickets you raised or that are assigned to you (Admin sees all) for the academic year, with latest status and assignee. Filter by status, type, category or ticket ID.',
        'document.php' => 'My Document (My Services > My Document) is the hub for: Digital Archive (official letters, upload your documents), My Bank Details, My Certificates, Pay Details (payslips), Old Pay Details (payslips till May 2023) and your RSSI Identity Card.',
        'bankdetails.php' => 'My Bank Details (My Document > My Bank Details): add or update your bank account. Choose Account Nature (Reimbursement Account or Savings Account), enter account number twice, bank name, IFSC, account holder name and upload the first page of the passbook, then Submit. The latest entry is used.',
        'pay_details.php' => 'Pay Details (My Document > Pay Details): pick the year and months to list your payslips with days paid, gross pay, net pay and HR comments, and download each payslip. Payslips before June 2023 are under Old Pay Details.',
        'digital_archive.php' => 'Digital Archive (My Document > Digital Archive): upload your documents (marksheets, PAN, Aadhaar, signed offer letter, certificates, previous employment, other) and see their verification status and remarks. Official letters issued to you are also listed here.',
        'my_certificate.php' => 'My Certificates (My Document > My Certificates): certificates, letters and badges awarded to you (appreciations, awards, joining/experience letters) with gems earned. Admin can issue new certificates here.',
        'redeem_gems.php' => 'Gems: you earn gems with certificates/badges. You can request a redemption (Voucher or Bank payment) once your balance reaches at least 1000 gems; requests are Under review, then Approved or Rejected. You can also spend points in Rewards & Recognition > Gems Mart and track them in My Orders.',
        'gems-mart.php' => 'Gems Mart (Rewards & Recognition > Gems Mart): spend your gem points on products: add to cart and Place Order. Track orders in Rewards & Recognition > My Orders (Pending, Shipped, Delivered, Refunded).',
        'hrms.php' => <<<TXT
Profile (top-right menu > My Profile): view and update your details: contact numbers, emails, addresses, date of birth, ID numbers, family and emergency contacts, education, experience, photo.
Some fields are changed directly; others create a change request that HR approves in Worklist > HRMS Worklist (you'll see which fields are under review). Only one pending request per field at a time. For qualification, experience or caste changes, upload the supporting document and tick the confirmation. Employment fields (designation, grade, supervisor, branch, etc.) can only be changed by authorised staff, who see the Employment Change History.
TXT,
        'resetpassword.php' => 'Reset Password (top-right menu > Reset Password): enter your current password, then the new password twice and submit. If you have forgotten your current password, contact the administration.',
        'setup_2fa.php' => 'Enable 2FA (top-right menu > Enable 2FA): install Google or Microsoft Authenticator, scan the QR code (or type the setup key), click Start Verification, enter the 6-digit code sent to your email and then the 6-digit code from the app.',
        'allocation.php' => 'My Allocation (My Services > My Allocation): your timesheet for a month range: scheduled workdays, days worked, leave taken, absent days, missing punch-outs, Allocation Index (days worked as % of scheduled days), late count and exception count. Tick "4-month breakdown" to split into Apr-Jul, Aug-Nov, Dec-Mar.',
        'scan.php' => 'Marking attendance: open Attendance Portal > QR Attendance Scanner and scan your ID QR code (or upload a QR image). Location access must be allowed and you must be at an office location. Missed a punch? Raise an exception in Exception > Raise Exception.',
        'attendx.php' => 'Attendance Portal: links to QR Attendance Scanner, Remote Attendance, Daily In-Out Report, Monthly Attendance Report, Associate Attendance Follow-up, Student Attendance Summary (SAS) and User Trend Analytics, depending on your access.',
        'iexplore.php' => 'Courses (iExplore Learner > Courses): find a course by ID, language and type, open it and complete the assessment. If a completed external course is not reflected, submit an update request; it is updated within 24 hours.',
        'my_learning.php' => 'My Learnings (iExplore Learner > My Learnings): your latest attempt per course with score, status (Completed / Incomplete), certificate status (Active / Expired) and valid-until date. Managers can also see their reportees.',
        'my_appraisal.php' => <<<TXT
My Appraisal (Performance Management > My Appraisal): your goal sheets (as appraisee, manager or reviewer tabs) with status and IPF. Click the goal sheet ID to open it.
Workflow: goal sheet created > continuous feedback (comments on each goal) > appraisee submits self-assessment (opens 30 days before the end date) > immediate manager (if any) and manager rate each item 0-5 and submit > reviewer approves (IPF released) > appraisee accepts or rejects the IPF from the goal sheet page (within 3 days) > process closed. IPF = sum(rating x weightage) / sum(weightage). Each goal sheet page has a "How it works" guide.
TXT,
        'gps.php' => 'My Assets (GPS > My Assets): assets tagged to you with status and verification details. Authorised staff can add assets, bulk update tags/status and see history.',
        'view_shift.php' => 'View Shift (Schedule Hub > View Shift): working days, shift time and date range of schedules, filterable by associate, date and day.',
        'medimate.php' => 'Medimate: submit a domiciliary health insurance claim. First time, fill the complete claim form including bank details; next time the bank details are pre-filled. Use Track Your Claim to follow it.',
        'third_party_submission.php' => 'Third Party Payment Submission (Claims and Advances): request payment to a vendor. Search an existing vendor or enter vendor details (name, contact, GST, bank account, IFSC), then invoice number, date, amount, academic year, category (Services, Goods, Rent, Maintenance, Subscription, Other), purpose, and upload the bill (PDF/JPG/PNG, max 5 MB).',
        'resourcehub.php' => 'Resource Hub (My Services > Resource Hub): company policies and documents (HR Policy, Internal, Public, Confidential). Search by name and open the policy document.',
        'home.php' => 'Home: greetings, latest updates, calendar with holidays and events, quick links, opinion polls, recognitions and posts.',
    ];
}

/** Guide for one page (manual text first, then the auto-extracted details). */
function rcb_page_guide($page)
{
    static $auto = null;
    if ($auto === null) $auto = require __DIR__ . '/chatbot_guide_auto.php';
    $manual = rcb_manual_guides();
    $a = $auto[$page] ?? null;
    if (!$a && !isset($manual[$page])) return null;
    $out = ['page' => $page, 'url' => $page];
    if ($a) {
        $out['title'] = $a['t'];
        $out['menu'] = $a['menu'] ? trim(($a['s'] ? $a['s'] . ' > ' : '') . $a['t']) : (($a['s'] ? $a['s'] . ' (opened from another page in this section)' : 'Not in the menu'));
    }
    if (isset($manual[$page])) $out['how_to'] = $manual[$page];
    if ($a) foreach (['h' => 'on_screen', 'f' => 'fields', 'a' => 'actions', 'o' => 'choices', 'n' => 'notes'] as $k => $label) {
        if (!empty($a[$k])) $out[$label] = $a[$k];
    }
    return $out;
}

/** One line per page the user can open: used in the assistant's instructions. */
function rcb_page_index(callable $canAccess)
{
    $auto = require __DIR__ . '/chatbot_guide_auto.php';
    $lines = [];
    foreach ($auto as $page => $a) {
        if (!$canAccess($page)) continue;
        $where = $a['menu'] ? trim(($a['s'] ? $a['s'] . ' > ' : '') . $a['t']) : $a['t'] . ' [' . ($a['s'] ?: 'no menu') . ', sub-page]';
        $lines[] = "- {$page}: {$where}";
    }
    foreach (['my_leave.php' => 'My Leave Record [Apply for Leave > Quick Links]', 'redeem_gems.php' => 'Redeem Gems [Rewards]'] as $p => $w) {
        if (!isset($auto[$p]) && $canAccess($p)) $lines[] = "- {$p}: {$w}";
    }
    return implode("\n", $lines);
}
