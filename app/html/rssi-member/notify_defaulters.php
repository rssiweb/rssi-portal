<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include __DIR__ . "/defaulters_query.php";

header('Content-Type: application/json');

function out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if (!isLoggedIn("aid")) {
    out(['success' => false, 'message' => 'Not logged in'], 401);
}
validation();

// TODO: restrict to admin/HR, e.g. if ($role !== 'Admin') out(['success'=>false,'message'=>'Forbidden'], 403);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(['success' => false, 'message' => 'POST required'], 405);
}

$action      = $_POST['action'] ?? '';
$channel     = $_POST['channel'] ?? '';
$associateId = trim($_POST['associateId'] ?? '');

if ($associateId === '' || !in_array($action, ['preview', 'send'], true) || !in_array($channel, ['email', 'whatsapp'], true)) {
    out(['success' => false, 'message' => 'Invalid request'], 400);
}
// WhatsApp has no server-side send; the browser opens the wa.me link
if ($channel === 'whatsapp' && $action === 'send') {
    out(['success' => false, 'message' => 'Use the WhatsApp link from the preview.'], 400);
}

// ---------- Fetch associate + all pending/expired courses ----------
$res = pg_query_params($con, getDefaulterQuery(), [$associateId]);
$a = null;
if ($res) {
    while ($row = pg_fetch_assoc($res)) {
        if ($a === null) {
            $a = [
                'id'         => $row['associatenumber'],
                'name'       => $row['fullname'],
                'email'      => $row['email'],
                'phone'      => $row['phone'],
                'supervisor' => $row['supervisor_email'],
                'courses'    => [],
            ];
        }
        $a['courses'][] = $row;
    }
}
if (!$a) {
    out(['success' => false, 'message' => 'No pending/expired courses found for this associate.'], 404);
}

$now = date("d/m/Y g:i a");

// ---------- Build content ----------
$td = 'style="border:1px solid #ddd;padding:8px;"';
$th = 'style="border:1px solid #ddd;padding:8px;text-align:left;"';
$rows = '';
$waList = '';
foreach ($a['courses'] as $i => $c) {
    $expired = !empty($c['expired_on']) ? date("d/m/Y", strtotime($c['expired_on'])) : '-';
    $rows .= "<tr><td $td>" . ($i + 1) . "</td>"
        . "<td $td>" . htmlspecialchars($c['courseid']) . "</td>"
        . "<td $td>" . htmlspecialchars($c['coursename']) . "</td>"
        . "<td $td>" . htmlspecialchars($c['status']) . "</td>"
        . "<td $td>$expired</td></tr>";

    $waList .= ($i + 1) . ". " . $c['coursename'] . " (" . $c['courseid'] . ") - " . $c['status']
        . (!empty($c['expired_on']) ? " (expired on $expired)" : "") . "\n";
}
$courseTable = '<table style="border-collapse:collapse;width:100%;font-family:Arial,sans-serif;font-size:14px;">'
    . "<thead><tr style=\"background:#f2f2f2;\"><th $th>#</th><th $th>Course ID</th><th $th>Course Name</th><th $th>Status</th><th $th>Expired On</th></tr></thead>"
    . "<tbody>$rows</tbody></table>";

$count = count($a['courses']);

// ================= EMAIL =================
if ($channel === 'email') {
    if ($action === 'preview') {
        $html = '<div style="font-family:Arial,sans-serif;font-size:14px;">'
            . '<p>Dear ' . htmlspecialchars($a['name']) . ' (' . htmlspecialchars($a['id']) . '),<br><br>'
            . 'As of ' . htmlspecialchars($now) . ', our records show that you are a defaulter for the following mandatory course(s). Please complete them at the earliest.</p>'
            . $courseTable
            . '<p>You can take these courses on the <a href="https://login.rssi.in/rssi-member/iexplore.php">iExplore Learning</a> portal, and check your progress anytime from <a href="https://login.rssi.in/rssi-member/my_learning.php">My Learning</a>. '
            . 'Your immediate supervisor has been marked in copy of this email. For more information, please contact your HR or immediate supervisor.</p>'
            . '<hr>Need help? Call us +91 7980168159 or contact us at info@rssi.in</div>';

        out([
            'success'  => true,
            'to'       => $a['email'],
            'cc'       => $a['supervisor'],
            'subject'  => "Action Required: {$count} Mandatory Course(s) Pending/Expired",
            'html'     => $html,
            'can_send' => !empty($a['email']),
            'warning'  => empty($a['email']) ? 'No email address on file for this associate.' : null,
        ]);
    }

    // send
    if (empty($a['email'])) {
        out(['success' => false, 'message' => 'No email address on file.'], 422);
    }
    try {
        sendEmail("defaulter_notice", [
            "applicantid"   => $a['id'],
            "applicantname" => $a['name'],
            "coursecount"   => $count,
            "coursetable"   => $courseTable,
            "now"           => $now,
        ], $a['email'], true, $a['supervisor'] ?? '');
        out(['success' => true, 'message' => 'Email sent to ' . $a['email']]);
    } catch (Throwable $e) {
        error_log("Defaulter email failed for {$a['id']}: " . $e->getMessage());
        out(['success' => false, 'message' => 'Email could not be sent.'], 500);
    }
}

// ================= WHATSAPP (preview + wa.me link) =================
$digits = preg_replace('/\D/', '', (string)$a['phone']);
if (strlen($digits) === 10) {
    $digits = '91' . $digits;              // default to India
}
$validPhone = strlen($digits) >= 11;

$text = "Dear {$a['name']},\n\n"
    . "You are a defaulter for the following mandatory course(s):\n\n"
    . $waList
    . "\nPlease complete them at the earliest on iExplore Learning: https://login.rssi.in/rssi-member/iexplore.php\n"
    . "You can check your progress anytime here: https://login.rssi.in/rssi-member/my_learning.php\n\n"
    . "For help, contact info@rssi.in or +91 7980168159.";

out([
    'success'  => true,
    'to'       => $a['phone'],
    'text'     => $text,
    'link'     => $validPhone ? 'https://wa.me/' . $digits . '?text=' . rawurlencode($text) : null,
    'can_send' => $validPhone,
    'warning'  => $validPhone ? null : 'No valid phone number on file for this associate.',
]);
