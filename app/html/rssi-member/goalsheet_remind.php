<?php

/**
 * Goal sheet reminders (ipf-management.php > Remind): email or WhatsApp the person the goal sheet is waiting for.
 * Who is reminded depends on the stage:
 *   self-assessment          -> appraisee         (appraisee_response.php)
 *   immediate manager review -> manager1          (manager_response.php)
 *   manager evaluation       -> manager           (manager_response.php)
 *   reviewer approval        -> reviewer          (reviewer_response.php)
 *   IPF released             -> appraisee: discussion feedback + accept / reject
 * Access: this page is controlled in the Access Panel (Admin by default, see migrations/goalsheet_reminders.sql).
 *
 * POST (fetch, header X-Requested-With: fetch), JSON out:
 *   action=preview       ids[], note   -> what would be sent to whom (nothing is sent)
 *   action=send_email    ids[], note   -> sends the emails, logs them
 *   action=log_whatsapp  goalsheetid, note -> logs a WhatsApp reminder (the message is sent from the user's WhatsApp)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
require_once __DIR__ . '/goalsheet_due_util.php';   // due dates (business days before the end date), set by Admin

header('Content-Type: application/json');
date_default_timezone_set('Asia/Kolkata');

function gr_out(array $data, int $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if (!isLoggedIn("aid")) gr_out(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') gr_out(['success' => false, 'message' => 'Invalid request.'], 400);
require_once __DIR__ . '/config/menu_config.php';
if (!MenuConfig::canAccessPage('goalsheet_remind.php') || $filterstatus !== 'Active') gr_out(['success' => false, 'message' => "You don't have access to send goal sheet reminders."], 403);

const GR_BASE = 'https://login.rssi.in/rssi-member/';

/** Who the goal sheet is waiting for: [stage, role label, recipient id, action text, page, due date or ''] or null */
function gr_stage(array $g): ?array
{
    if (!empty($g['ipf_process_closed_on'])) return null;
    $yes = fn($v) => ($v ?? '') === 'yes';
    if (!$yes($g['appraisee_response_complete'])) {
        return [
            'self',
            'Appraisee',
            $g['appraisee_associatenumber'],
            'submit your self-assessment',
            'appraisee_response.php',
            ''   // due date: grd_due() in goalsheet_due_util.php
        ];
    }
    if (!empty($g['manager1_associatenumber']) && !$yes($g['manager1_evaluation_complete'])) {
        return ['manager1', 'Immediate Manager', $g['manager1_associatenumber'], 'complete the immediate manager evaluation', 'manager_response.php', ''];
    }
    if (!$yes($g['manager_evaluation_complete'])) {
        return ['manager', 'Manager', $g['manager_associatenumber'], 'complete the manager evaluation', 'manager_response.php', ''];
    }
    if (!$yes($g['reviewer_response_complete'])) {
        return ['reviewer', 'Reviewer', $g['reviewer_associatenumber'], 'complete the review and approve the IPF', 'reviewer_response.php', ''];
    }
    if (empty($g['ipf_response'])) {
        return [
            'ipf',
            'Appraisee',
            $g['appraisee_associatenumber'],
            'share your feedback on the appraisal discussion and accept or reject your IPF',
            'appraisee_response.php',
            ''   // due date: grd_due() in goalsheet_due_util.php
        ];
    }
    return null;
}

/** Build the reminders for the given goal sheet ids: [items, skipped] */
function gr_build($con, array $ids, string $note, string $senderName): array
{
    $items = [];
    $skipped = [];
    if (!$ids) return [$items, $skipped];
    $r = pg_query_params($con, "SELECT g.*, a.fullname AS appraisee_name FROM appraisee_response g
        LEFT JOIN rssimyaccount_members a ON a.associatenumber = g.appraisee_associatenumber
        WHERE g.goalsheetid::text = ANY($1::text[])", ['{' . implode(',', array_map(fn($i) => '"' . str_replace(['\\', '"'], '', $i) . '"', $ids)) . '}']);
    $sheets = [];
    if ($r) while ($g = pg_fetch_assoc($r)) $sheets[$g['goalsheetid']] = $g;

    $people = [];
    $need = [];
    foreach ($sheets as $g) if ($st = gr_stage($g)) $need[] = $st[2];
    $need = array_values(array_filter(array_map('strval', $need), 'strlen'));
    $cfg = grd_settings($con);
    if ($need) {
        $pr = pg_query_params(
            $con,
            "SELECT associatenumber, fullname, email, phone, filterstatus, supervisor FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
            ['{' . implode(',', array_map(fn($i) => '"' . str_replace(['\\', '"'], '', (string)$i) . '"', array_unique($need))) . '}']
        );
        if ($pr) while ($p = pg_fetch_assoc($pr)) $people[$p['associatenumber']] = $p;
        // their supervisors (copied when a step is overdue)
        $sups = array_values(array_filter(array_unique(array_map(fn($x) => trim((string)$x['supervisor']), $people)), fn($x) => $x !== '' && !isset($people[$x])));
        if ($sups) {
            $sr = pg_query_params($con, "SELECT associatenumber, fullname, email, phone, filterstatus, supervisor FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
                ['{' . implode(',', array_map(fn($i) => '"' . str_replace(['\\', '"'], '', $i) . '"', $sups)) . '}']);
            if ($sr) while ($x = pg_fetch_assoc($sr)) $people[$x['associatenumber']] = $x;
        }
    }
    $last = [];
    $lr = @pg_query_params($con, "SELECT DISTINCT ON (goalsheetid) goalsheetid, channel, sent_on, sent_by FROM goalsheet_reminders
        WHERE goalsheetid = ANY($1::text[]) ORDER BY goalsheetid, sent_on DESC", ['{' . implode(',', array_map(fn($i) => '"' . str_replace(['\\', '"'], '', $i) . '"', $ids)) . '}']);
    if ($lr) while ($l = pg_fetch_assoc($lr)) $last[$l['goalsheetid']] = $l;

    foreach ($ids as $id) {
        $g = $sheets[$id] ?? null;
        if (!$g) {
            $skipped[] = ['goalsheetid' => $id, 'reason' => 'Goal sheet not found.'];
            continue;
        }
        $st = gr_stage($g);
        if (!$st) {
            $skipped[] = ['goalsheetid' => $id, 'reason' => 'Nothing is pending on this goal sheet.'];
            continue;
        }
        [$stage, $roleLabel, $to, $action, $page] = $st;
        $dueYmd = grd_due($g, $stage, $cfg);
        $due = $dueYmd !== '' ? date('d/m/Y', strtotime($dueYmd)) : '';
        $overdue = $dueYmd !== '' && $dueYmd < date('Y-m-d');
        // overdue: copy the supervisor of the person who is late (their reporting manager in HRMS), nobody else
        $cc = ['email' => '', 'name' => '', 'role' => '', 'note' => ''];
        if ($overdue) {
            $supId = trim((string)($people[$to]['supervisor'] ?? ''));
            $sup = $supId !== '' && $supId !== $to ? ($people[$supId] ?? null) : null;
            if ($sup && ($sup['filterstatus'] ?? '') === 'Active' && filter_var($sup['email'], FILTER_VALIDATE_EMAIL)) {
                $cc = ['email' => $sup['email'], 'name' => $sup['fullname'], 'role' => 'Supervisor', 'note' => ''];
            } else {
                $cc['note'] = $supId === '' ? 'No supervisor is set for ' . $people[$to]['fullname'] . ', so nobody was copied.'
                    : 'The supervisor (' . $supId . ') could not be copied: not active or no email address.';
            }
        }
        $p = $people[$to] ?? null;
        if (!$p || $to === '') {
            $skipped[] = ['goalsheetid' => $id, 'reason' => "No $roleLabel is set on this goal sheet."];
            continue;
        }
        if (($p['filterstatus'] ?? '') !== 'Active') {
            $skipped[] = ['goalsheetid' => $id, 'reason' => "The $roleLabel ({$p['fullname']}) is not active."];
            continue;
        }

        $mine = $to === $g['appraisee_associatenumber'];
        $whose = $mine ? 'the ' : (($g['appraisee_name'] ?: $g['appraisee_associatenumber']) . "'s ");
        $what = $action;
        $link = GR_BASE . $page . '?goalsheetid=' . urlencode($id);
        $subject = 'Reminder: please ' . $what . ' - Goal Sheet ' . $id;
        $year = str_replace('-', '–', (string)$g['appraisalyear']);
        $sheetName = $whose . $g['appraisaltype'] . ' ' . $year . ' goal sheet (ID: ' . $id . ')';
        $pendingText = [
            'self'     => 'your self-assessment for ' . $sheetName . ' is pending submission.',
            'manager1' => 'the immediate manager evaluation for ' . $sheetName . ' is pending.',
            'manager'  => 'the manager evaluation for ' . $sheetName . ' is pending.',
            'reviewer' => 'the review and IPF approval for ' . $sheetName . ' is pending.',
            'ipf'      => 'your response to the IPF for ' . $sheetName . ' is pending.',
        ][$stage];
        $lines = [
            'Dear ' . $p['fullname'] . ',',
            '',
            'According to our records, ' . $pendingText,
        ];

        if (!$mine) {
            $lines[] = 'Appraisee: ' . ($g['appraisee_name'] ?: '') . ' (' . $g['appraisee_associatenumber'] . ')';
        }

        if ($due !== '') {
            $lines[] = '';
            if ($stage === 'ipf') {
                $lines[] = $overdue ? 'Your response was due on ' . $due . '. Please submit it at the earliest.' : 'Please submit your response by ' . $due . '.';
            } else {
                $lines[] = $overdue ? 'The submission was due on ' . $due . '. Please submit it at the earliest.' : 'Please submit it by ' . $due . '.';
            }
        }
        // email only (WhatsApp cannot copy anyone)
        $ccLine = $cc['email'] !== '' ? 'A copy of this reminder has been sent to your supervisor, ' . $cc['name'] . '.' : '';

        if (trim($note) !== '') {
            $lines[] = '';
            $lines[] = trim($note);
        }

        $lines[] = '';
        $lines[] = 'Open Goal Sheet: ' . $link;
        $lines[] = '';
        $lines[] = 'Regards,';
        $lines[] = 'RSSI HR Team';

        $waText = implode("\n", $lines);
        if ($ccLine !== '') array_splice($lines, array_search('Open Goal Sheet: ' . $link, $lines, true), 0, [$ccLine, '']);
        $text = implode("\n", $lines);

        $phone = preg_replace('/\D/', '', (string)$p['phone']);
        if (strlen($phone) === 10) $phone = '91' . $phone;
        $items[] = [
            'goalsheetid' => $id,
            'stage'       => $stage,
            'role'        => $roleLabel,
            'to_id'       => $to,
            'to_name'     => $p['fullname'],
            'email'       => (string)$p['email'],
            'phone'       => (string)$p['phone'],
            'appraisee'   => trim(($g['appraisee_name'] ?: '') . ' (' . $g['appraisee_associatenumber'] . ')'),
            'subject'     => $subject,
            'text'        => $text,
            'link'        => $link,
            'wa_url'      => strlen($phone) >= 11 ? 'https://wa.me/' . $phone . '?text=' . rawurlencode($waText) : '',
            'due'         => $due,
            'overdue'     => $overdue,
            'cc_email'    => $cc['email'],
            'cc_name'     => $cc['name'],
            'cc_role'     => $cc['role'],
            'cc_note'     => $cc['note'],
            'last'        => isset($last[$id]) ? ucfirst($last[$id]['channel']) . ', ' . date('d M Y, g:i A', strtotime($last[$id]['sent_on'])) : '',
        ];
    }
    return [$items, $skipped];
}

function gr_log($con, string $goalsheetid, string $stage, string $to, string $channel, string $note, string $by)
{
    @pg_query_params(
        $con,
        "INSERT INTO goalsheet_reminders (goalsheetid, stage, recipient, channel, note, sent_by) VALUES ($1, $2, $3, $4, $5, $6)",
        [$goalsheetid, $stage, $to, $channel, $note === '' ? null : $note, $by]
    );
}

$action = $_POST['action'] ?? '';
$note = trim(str_replace("\r\n", "\n", (string)($_POST['note'] ?? '')));
if (mb_strlen($note) > 1000) gr_out(['success' => false, 'message' => 'Please keep the personal note under 1000 characters.'], 422);
$ids = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), (array)($_POST['ids'] ?? [])), 'strlen')));
if (count($ids) > 200) gr_out(['success' => false, 'message' => 'Please remind at most 200 goal sheets at a time.'], 422);

if ($action === 'preview') {
    [$items, $skipped] = gr_build($con, $ids, $note, (string)$fullname);
    gr_out(['success' => true, 'items' => $items, 'skipped' => $skipped]);
}

if ($action === 'send_email') {
    [$items, $skipped] = gr_build($con, $ids, $note, (string)$fullname);
    $sent = 0;
    $failed = [];
    foreach ($items as $it) {
        if ($it['email'] === '' || !filter_var($it['email'], FILTER_VALIDATE_EMAIL)) {
            $failed[] = $it['goalsheetid'] . ': ' . $it['to_name'] . ' has no valid email address.';
            continue;
        }
        // The email shows a button in place of the link line: message above it, "Regards, RSSI HR Team" below it
        [$bodyText, $signText] = array_pad(explode("Open Goal Sheet: " . $it['link'], $it['text'], 2), 2, '');
        $esc = fn($t) => nl2br(htmlspecialchars(trim($t), ENT_QUOTES, 'UTF-8'));
        $html = $esc($bodyText);
        $signHtml = $esc($signText);
        try {
            sendEmail('goalsheet_reminder', [
                'subject'   => $it['subject'],
                'body_html' => $html,
                'sign_html' => $signHtml,
                'link'      => htmlspecialchars($it['link'], ENT_QUOTES, 'UTF-8'),
            ], $it['email'], false, $it['cc_email']);
            gr_log($con, $it['goalsheetid'], $it['stage'], $it['to_id'], 'email', $note, (string)$associatenumber);
            $sent++;
            if ($it['cc_note'] !== '') $failed[] = $it['goalsheetid'] . ': sent, but ' . lcfirst($it['cc_note']);
        } catch (Throwable $e) {
            error_log('[goalsheet_remind] ' . $e->getMessage());
            $failed[] = $it['goalsheetid'] . ': the email to ' . $it['to_name'] . ' could not be sent.';
        }
    }
    foreach ($skipped as $s) $failed[] = $s['goalsheetid'] . ': ' . $s['reason'];
    gr_out([
        'success' => $sent > 0,
        'sent' => $sent,
        'failed' => $failed,
        'message' => $sent ? "Sent $sent reminder email" . ($sent === 1 ? '' : 's') . '.' : 'No reminder email was sent.'
    ]);
}

if ($action === 'log_whatsapp') {
    [$items] = gr_build($con, array_slice($ids, 0, 1), $note, (string)$fullname);
    if (!$items) gr_out(['success' => false, 'message' => 'Nothing to remind on this goal sheet.'], 409);
    gr_log($con, $items[0]['goalsheetid'], $items[0]['stage'], $items[0]['to_id'], 'whatsapp', $note, (string)$associatenumber);
    gr_out(['success' => true]);
}

gr_out(['success' => false, 'message' => 'Unknown action.'], 400);
