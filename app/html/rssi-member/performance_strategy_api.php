<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please sign in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
header('Content-Type: application/json');

/*
 * AI teaching plan for performance_report.php – asked for by the user, never automatically.
 * POST JSON { report: class figures only (no names or IDs), note: optional context from the teacher }
 * → { ok, plan: { summary, school_priorities[], classes[{class, goal, actions[{action, who, when}], check}], parents, monitoring[] } }
 * Same Gemini key and model as the rest of the portal (rephrase.php). Answers are kept for the session, so asking
 * again with the same figures and note doesn't call Gemini twice.
 */
$out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'message' => 'Method not allowed'], 405);
if (($role ?? '') !== 'Admin' && class_exists('MenuConfig') && !MenuConfig::canAccessPage('performance_report.php')) $out(['ok' => false, 'message' => 'You do not have access to the performance report.'], 403);

$raw = file_get_contents('php://input');
if (strlen($raw) > 60000) $out(['ok' => false, 'message' => 'The report is too large to send.']);
$in = json_decode($raw, true);
$rep = is_array($in['report'] ?? null) ? $in['report'] : null;
if (!$rep || empty($rep['classes']) || !is_array($rep['classes'])) $out(['ok' => false, 'message' => 'Load a report first.']);
$note = mb_substr(trim(strip_tags((string)($in['note'] ?? ''))), 0, 600);

// keep only the figures we expect (nothing that could identify a child)
$num = fn($v) => is_numeric($v) ? round((float)$v, 2) : null;
$classes = [];
foreach (array_slice($rep['classes'], 0, 30) as $c) {
    if (!is_array($c)) continue;
    $subj = function ($a) use ($num) { $o = []; foreach ((is_array($a) ? $a : []) as $k => $v) { if (is_string($k) && mb_strlen($k) <= 60) $o[$k] = $num($v); } return $o; };
    $classes[] = ['class' => mb_substr((string)($c['class'] ?? ''), 0, 40), 'status' => mb_substr((string)($c['status'] ?? ''), 0, 30),
        'students' => (int)($c['appeared'] ?? 0), 'average' => $num($c['avg'] ?? null), 'previous_average' => $num($c['prev'] ?? null),
        'pass_rate' => $num($c['pass'] ?? null), 'improved_share' => $num($c['improved'] ?? null),
        'weak_subjects' => $subj($c['weak'] ?? []), 'strong_subjects' => $subj($c['strong'] ?? []),
        'below_pass_mark' => (int)($c['below_pass'] ?? 0), 'close_to_pass_mark' => (int)($c['close_to_pass'] ?? 0)];
}
$m = is_array($rep['meta'] ?? null) ? $rep['meta'] : [];
$k = is_array($rep['kpi'] ?? null) ? $rep['kpi'] : [];
$facts = [
    'exam' => mb_substr((string)($m['exam'] ?? ''), 0, 30), 'academic_year' => mb_substr((string)($m['year'] ?? ''), 0, 12),
    'compared_with' => mb_substr((string)($m['prev'] ?? ''), 0, 30), 'next_exam' => mb_substr((string)($m['next'] ?? ''), 0, 40),
    'pass_mark_percent' => $num($m['pass_mark'] ?? null),
    'overall' => ['students' => (int)($k['appeared'] ?? 0), 'pass_rate' => $num($k['pass_pct'] ?? null), 'average' => $num($k['avg'] ?? null),
                  'previous_average' => $num($k['prev_avg'] ?? null), 'improved' => (int)($k['improved'] ?? 0), 'sat_both_terms' => (int)($k['compared'] ?? 0)],
    'classes' => $classes,
];

$key = 'pr_ai_' . md5(json_encode($facts) . '|' . $note);
if (!empty($_SESSION[$key])) $out(['ok' => true, 'plan' => $_SESSION[$key], 'cached' => true]);

$apiKey = $_ENV['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY') ?: '';
if ($apiKey === '' || !function_exists('curl_init')) $out(['ok' => false, 'message' => 'AI suggestions are not set up on this server.']);

$prompt = "You are an experienced academic coordinator at a small NGO school in India (RSSI NGO and Kalpana Buds School) serving children from low-income families."
    . " Teachers have limited time and resources. Using the exam results below, write a practical teaching strategy for the period until the next exam."
    . "\nRules: plain, simple English a busy teacher understands; concrete and doable (small groups, worksheets, peer buddies, short tests, parent contact, activity-based learning);"
    . " no jargon; do not invent numbers that are not in the data; no student names; each action under 25 words."
    . "\nReturn ONLY JSON with this shape:"
    . ' {"summary": "2-3 sentences on the overall picture", "school_priorities": ["3-5 items"],'
    . ' "classes": [{"class": "exact class name from the data", "goal": "one measurable goal for the next exam", "actions": [{"action": "...", "who": "class teacher / subject teacher / centre in-charge / peer buddies", "when": "e.g. daily, weekly, by week 3"}], "check": "how to check progress"}],'
    . ' "parents": "1-2 sentences on involving parents", "monitoring": ["2-4 items on how the centre in-charge tracks progress"]}'
    . "\nGive 3-5 actions per class, focused on that class's weak subjects and the number of students below or close to the pass mark. Include every class in the data."
    . ($note !== '' ? "\nContext from the teacher: " . $note : '')
    . "\nData: " . json_encode($facts, JSON_UNESCAPED_UNICODE);

$ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey],
    CURLOPT_POSTFIELDS => json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => ['temperature' => 0.4, 'maxOutputTokens' => 6000, 'responseMimeType' => 'application/json', 'thinkingConfig' => ['thinkingBudget' => 0]],
    ]),
]);
$res = curl_exec($ch);
$http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$txt = $res ? (json_decode($res, true)['candidates'][0]['content']['parts'][0]['text'] ?? '') : '';
$plan = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', (string)$txt)), true);
if (!is_array($plan)) {
    if (function_exists('el_add')) el_add('warning', 'performance_strategy_api: Gemini gave no usable answer (HTTP ' . $http . ')');
    $out(['ok' => false, 'message' => 'The AI did not give a usable answer this time. Please try again.']);
}

// tidy: only text, sensible lengths
$s = fn($v, $n = 400) => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string)$v))), 0, $n);
$sl = fn($a, $n = 8) => array_values(array_filter(array_map(fn($x) => $s($x, 300), array_slice(is_array($a) ? $a : [], 0, $n)), fn($x) => $x !== ''));
$clean = ['summary' => $s($plan['summary'] ?? '', 700), 'school_priorities' => $sl($plan['school_priorities'] ?? []), 'classes' => [],
          'parents' => $s($plan['parents'] ?? '', 500), 'monitoring' => $sl($plan['monitoring'] ?? [], 6)];
foreach (array_slice(is_array($plan['classes'] ?? null) ? $plan['classes'] : [], 0, 30) as $c) {
    if (!is_array($c)) continue;
    $acts = [];
    foreach (array_slice(is_array($c['actions'] ?? null) ? $c['actions'] : [], 0, 8) as $a) {
        $a = is_array($a) ? $a : ['action' => $a];
        if ($s($a['action'] ?? '') === '') continue;
        $acts[] = ['action' => $s($a['action'] ?? '', 300), 'who' => $s($a['who'] ?? '', 80), 'when' => $s($a['when'] ?? '', 80)];
    }
    $clean['classes'][] = ['class' => $s($c['class'] ?? '', 60), 'goal' => $s($c['goal'] ?? '', 300), 'actions' => $acts, 'check' => $s($c['check'] ?? '', 300)];
}
$_SESSION[$key] = $clean;
$out(['ok' => true, 'plan' => $clean]);
