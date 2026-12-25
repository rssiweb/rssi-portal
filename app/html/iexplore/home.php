<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
include("../../util/email.php");

/* =====================================================================
 * Helpers for this page (prefixed xp_ so they never clash with other files)
 * ===================================================================== */
function xp_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// Pick a Bootstrap icon for an exam group from its name
function xp_icon($name)
{
    $n = mb_strtolower((string)$name, 'UTF-8');
    $map = [
        '/bank/'                         => 'bi-bank2',
        '/civil|upsc|\bias\b/'           => 'bi-building',
        '/\bssc\b/'                      => 'bi-journal-check',
        '/rail/'                         => 'bi-train-front',
        '/defen[cs]e|army|navy|police/'  => 'bi-shield-check',
        '/teach|ctet|education/'         => 'bi-easel',
        '/\bai\b|artificial|machine|data/' => 'bi-cpu',
        '/\bit\b|software|tech|coding|program/' => 'bi-laptop',
        '/medical|nurs|health/'          => 'bi-heart-pulse',
        '/law|judic/'                    => 'bi-briefcase',
        '/other/'                        => 'bi-collection',
    ];
    foreach ($map as $pattern => $icon) {
        if (preg_match($pattern . 'u', $n)) {
            return $icon;
        }
    }
    return 'bi-mortarboard';
}

/* =====================================================================
 * Load all active exams with their group / master / categories
 * ===================================================================== */
$query = "
SELECT
    e.id AS exam_id,
    e.name AS exam_name,
    e.total_duration AS duration,
    e.total_questions AS total_questions,
    e.created_at AS created_date,
    e.language,
    e.show_answer,
    e.is_restricted,
    e.is_paid,
    e.section_wise,
    e.mastery_score,
    e.is_certification_course,
    tem.id AS master_id,
    tem.exam_name AS master_name,
    teg.id AS group_id,
    teg.group_name,
    COALESCE(
        JSON_AGG(JSON_BUILD_OBJECT('id', c.id, 'name', c.name, 'count', ec.question_count) ORDER BY c.name)
        FILTER (WHERE c.id IS NOT NULL), '[]'
    ) AS cats
FROM test_exams e
LEFT JOIN test_exam_master tem ON tem.id = e.exam_master_id
LEFT JOIN test_exam_groups teg ON teg.id = tem.group_id
LEFT JOIN test_exam_categories ec ON ec.exam_id = e.id
LEFT JOIN test_categories c ON c.id = ec.category_id
WHERE e.is_active = true
GROUP BY e.id, tem.id, teg.id
ORDER BY e.created_at DESC;
";

$result = pg_query($con, $query);
if (!$result) {
    echo "Error fetching exams.";
    exit;
}
$rows = pg_fetch_all($result) ?: [];

$exams = [];        // everything the cards need
$groupMap = [];     // group -> masters -> counts (for filters / tiles)
$catMap = [];       // category -> count
$langMap = [];      // language -> count
$totalQuestions = 0;
$certCount = 0;
$sectionWiseCount = 0;

foreach ($rows as $r) {
    $gid = (int)($r['group_id'] ?? 0);
    $gname = $r['group_name'] ?: 'Other tests';
    $mid = (int)($r['master_id'] ?? 0);
    $mname = $r['master_name'] ?: 'Other tests';

    $cats = json_decode($r['cats'], true);
    if (!is_array($cats)) {
        $cats = [];
    }
    $langs = array_values(array_filter(array_map('trim', explode(',', (string)$r['language'])), 'strlen'));
    $paid = ($r['is_paid'] === 't');
    $restricted = ($r['is_restricted'] === 't');
    $showAnswer = ($r['show_answer'] === 't');
    $sectionWise = ($r['section_wise'] === 't');
    $isCertification = ($r['is_certification_course'] === 't');
    $masteryScore = ($r['mastery_score'] !== null && $r['mastery_score'] !== '') ? (float)$r['mastery_score'] : null;
    $ts = strtotime($r['created_date']);

    if ($isCertification) $certCount++;
    if ($sectionWise) $sectionWiseCount++;

    $exams[] = [
        'id'              => (int)$r['exam_id'],
        'name'            => $r['exam_name'],
        'group_id'        => $gid,
        'group'           => $gname,
        'master_id'       => $mid,
        'master'          => $mname,
        'duration'        => (int)$r['duration'],
        'questions'       => (int)$r['total_questions'],
        'cats'            => $cats,
        'langs'           => $langs,
        'paid'            => $paid,
        'restricted'      => $restricted,
        'showAnswer'      => $showAnswer,
        'sectionWise'     => $sectionWise,
        'masteryScore'    => $masteryScore,
        'isCertification' => $isCertification,
        'created'         => $ts ? date('d M Y', $ts) : '',
        'ts'              => (int)$ts,
        'isNew'           => $ts && $ts > (time() - 14 * 86400),
    ];

    $totalQuestions += (int)$r['total_questions'];

    if (!isset($groupMap[$gid])) {
        $groupMap[$gid] = ['id' => $gid, 'name' => $gname, 'count' => 0, 'masters' => []];
    }
    $groupMap[$gid]['count']++;
    if (!isset($groupMap[$gid]['masters'][$mid])) {
        $groupMap[$gid]['masters'][$mid] = ['id' => $mid, 'name' => $mname, 'count' => 0];
    }
    $groupMap[$gid]['masters'][$mid]['count']++;

    foreach ($cats as $c) {
        $cid = (int)$c['id'];
        if (!isset($catMap[$cid])) {
            $catMap[$cid] = ['id' => $cid, 'name' => $c['name'], 'count' => 0];
        }
        $catMap[$cid]['count']++;
    }
    foreach ($langs as $l) {
        $langMap[$l] = ($langMap[$l] ?? 0) + 1;
    }
}

// Sort: groups by name ("Other" last), masters by number of tests, categories by name
uasort($groupMap, function ($a, $b) {
    if ($a['id'] === 0) return 1;
    if ($b['id'] === 0) return -1;
    return strcasecmp($a['name'], $b['name']);
});
foreach ($groupMap as &$g) {
    uasort($g['masters'], function ($a, $b) {
        return $b['count'] <=> $a['count'] ?: strcasecmp($a['name'], $b['name']);
    });
    $g['masters'] = array_values($g['masters']);
}
unset($g);
$groupList = array_values($groupMap);
usort($catMap, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});
ksort($langMap);

$totalExams = count($exams);

/* =====================================================================
 * Who has taken each test (social proof)
 * Counts use finished attempts only. Faces: only photos people uploaded on iExplore AND chose to show;
 * everyone else is a coloured circle with initials. Names are never shown.
 * ===================================================================== */
require_once __DIR__ . '/../../util/iexplore_media.php';
$xpStats = [];      // exam id -> attempts, takers, passPct, rating, ratings, faces[]
$xpLearners = 0;
$xpAttempts = 0;
$photoCol = qb_has_col($con, 'test_users', 'photo');
$sr = @pg_query($con, "
    SELECT ue.exam_id, COUNT(*) AS attempts, COUNT(DISTINCT ue.user_id) AS takers,
           COUNT(*) FILTER (WHERE e.mastery_score IS NOT NULL) AS judged,
           COUNT(*) FILTER (WHERE e.mastery_score IS NOT NULL AND e.total_questions > 0
                            AND ue.score * 100.0 / e.total_questions >= e.mastery_score) AS passed
    FROM test_user_exams ue
    JOIN test_user_sessions s ON s.user_exam_id = ue.id AND s.status = 'submitted'
    JOIN test_exams e ON e.id = ue.exam_id AND e.is_active = true
    GROUP BY ue.exam_id");
foreach (($sr ? pg_fetch_all($sr) : []) ?: [] as $r) {
    $xpStats[(int)$r['exam_id']] = [
        'attempts' => (int)$r['attempts'],
        'takers'   => (int)$r['takers'],
        'passPct'  => (int)$r['judged'] >= 5 ? (int)round($r['passed'] * 100 / $r['judged']) : null,
        'rating'   => null,
        'ratings'  => 0,
        'faces'    => [],
    ];
}
$sr = @pg_query($con, "
    SELECT COUNT(DISTINCT ue.user_id) AS learners, COUNT(*) AS attempts
    FROM test_user_exams ue JOIN test_user_sessions s ON s.user_exam_id = ue.id AND s.status = 'submitted'");
if ($sr && ($r = pg_fetch_assoc($sr))) {
    $xpLearners = (int)$r['learners'];
    $xpAttempts = (int)$r['attempts'];
}
if ($xpStats && qb_has_table($con, 'test_exam_feedback')) {
    $sr = @pg_query($con, "SELECT exam_id, ROUND(AVG(rating)::numeric, 1) AS avg, COUNT(*) AS n FROM test_exam_feedback WHERE rating IS NOT NULL GROUP BY exam_id");
    foreach (($sr ? pg_fetch_all($sr) : []) ?: [] as $r) {
        if (!isset($xpStats[(int)$r['exam_id']]) || (int)$r['n'] < 3) continue;   // too few ratings to be useful
        $xpStats[(int)$r['exam_id']]['rating'] = (float)$r['avg'];
        $xpStats[(int)$r['exam_id']]['ratings'] = (int)$r['n'];
    }
}
if ($xpStats) {
    $photoSql = $photoCol ? "CASE WHEN COALESCE(u.show_photo, true) THEN u.photo END" : "NULL";
    $sr = @pg_query($con, "
        SELECT exam_id, name, photo FROM (
            SELECT ue.exam_id, u.name, $photoSql AS photo,
                   ROW_NUMBER() OVER (PARTITION BY ue.exam_id ORDER BY ($photoSql) IS NULL, MAX(s.session_end) DESC NULLS LAST) AS rn
            FROM test_user_exams ue
            JOIN test_user_sessions s ON s.user_exam_id = ue.id AND s.status = 'submitted'
            JOIN test_users u ON u.id::text = ue.user_id::text
            GROUP BY ue.exam_id, u.id, u.name" . ($photoCol ? ", u.photo, u.show_photo" : "") . "
        ) x WHERE rn <= 4 ORDER BY exam_id, rn");
    foreach (($sr ? pg_fetch_all($sr) : []) ?: [] as $r) {
        if (!isset($xpStats[(int)$r['exam_id']])) continue;
        $xpStats[(int)$r['exam_id']]['faces'][] = [
            'img' => $r['photo'] ? qb_image_url($r['photo'], '../', 64, 64) : '',
            'ini' => iex_initials((string)$r['name']),
            'bg'  => iex_avatar_color((string)$r['name']),
        ];
    }
}
$popular = array_filter(array_map(fn($st) => $st['takers'], $xpStats), fn($n) => $n >= 5);
arsort($popular);
$popular = array_flip(array_slice(array_keys($popular), 0, 5));   // the five most taken tests
foreach ($exams as &$e) {
    $e['stats'] = $xpStats[$e['id']] ?? ['attempts' => 0, 'takers' => 0, 'passPct' => null, 'rating' => null, 'ratings' => 0, 'faces' => []];
    $e['popular'] = isset($popular[$e['id']]);
}
unset($e);

/** The row of faces + "N learners" (HTML). */
function xp_people(array $st, string $cls = ''): string
{
    if ($st['takers'] < 1) return '<div class="xp-people ' . $cls . ' none"><i class="bi bi-stars"></i> Be one of the first to take this test</div>';
    $h = '<div class="xp-people ' . $cls . '"><span class="xp-faces" aria-hidden="true">';
    foreach ($st['faces'] as $f) {
        $h .= $f['img']
            ? '<span class="xp-face" style="background:' . $f['bg'] . '"><img src="' . xp_h($f['img']) . '" alt="" loading="lazy" onerror="this.remove()">' . xp_h($f['ini']) . '</span>'
            : '<span class="xp-face" style="background:' . $f['bg'] . '">' . xp_h($f['ini']) . '</span>';
    }
    $more = $st['takers'] - count($st['faces']);
    if ($more > 0) $h .= '<span class="xp-face more">+' . ($more > 999 ? round($more / 1000, 1) . 'k' : $more) . '</span>';
    $h .= '</span><span class="xp-people-txt"><strong>' . number_format($st['takers']) . '</strong> learner' . ($st['takers'] === 1 ? '' : 's') . ($cls === 'in-modal' ? ' took this test' : '') . '</span>';
    if ($st['rating'] !== null) $h .= '<span class="xp-rate" title="' . $st['ratings'] . ' ratings"><i class="bi bi-star-fill"></i>' . number_format($st['rating'], 1) . '</span>';
    return $h . '</div>';
}
$masterTotal = 0;
foreach ($groupList as $g) {
    if ($g['id'] !== 0) {
        $masterTotal += count($g['masters']);
    }
}
$groupTotal = count(array_filter($groupList, function ($g) {
    return $g['id'] !== 0;
}));

/* =====================================================================
 * SEO: title / description / canonical depend on ?group= and ?master=
 * ===================================================================== */
$selGroup = (int)($_GET['group'] ?? 0);
$selMaster = (int)($_GET['master'] ?? 0);
$selGroupName = '';
$selMasterName = '';
foreach ($groupList as $g) {
    if ($g['id'] === $selGroup) {
        $selGroupName = $g['name'];
    }
    foreach ($g['masters'] as $m) {
        if ($m['id'] === $selMaster && $selMaster > 0) {
            $selMasterName = $m['name'];
            if (!$selGroupName) {
                $selGroup = $g['id'];
                $selGroupName = $g['name'];
            }
        }
    }
}
if (!$selMasterName) {
    $selMaster = 0;
}
if (!$selGroupName) {
    $selGroup = 0;
}

if ($selMasterName) {
    $topic = $selMasterName;
    $pageTitle = $selMasterName . " Mock Tests & Practice Exams | Exam Portal";
    $h1 = $selMasterName . " mock tests & practice exams";
} elseif ($selGroupName) {
    $topic = $selGroupName . " exams";
    $pageTitle = $selGroupName . " Mock Tests & Practice Exams | Exam Portal";
    $h1 = $selGroupName . " mock tests & practice exams";
} else {
    $topic = "competitive exams, IT and AI";
    $pageTitle = "Online Mock Tests & Practice Exams for Every Exam | Exam Portal";
    $h1 = "Practice tests for every exam, in one place";
}
$metaDescription = "Practise online tests for " . $topic . ". See the duration, number of questions and topics covered before you start. "
    . $totalExams . " tests across " . max($groupTotal, 1) . " exam groups.";

$host = preg_replace('/[^a-z0-9\.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? '');
$basePath = strtok($_SERVER['SCRIPT_NAME'] ?? '', '?');
$canonicalParams = [];
if ($selGroup) {
    $canonicalParams['group'] = $selGroup;
}
if ($selMaster) {
    $canonicalParams['master'] = $selMaster;
}
$canonical = 'https://' . $host . $basePath . ($canonicalParams ? '?' . http_build_query($canonicalParams) : '');

// Structured data: list of tests + FAQ
$ldItems = [];
$pos = 1;
foreach ($exams as $e) {
    if ($selMaster && $e['master_id'] !== $selMaster) continue;
    if ($selGroup && $e['group_id'] !== $selGroup) continue;
    $ldItems[] = [
        '@type' => 'ListItem',
        'position' => $pos++,
        'name' => $e['name'],
        'url' => 'https://' . $host . $basePath . '#exam-' . $e['id'],
    ];
    if ($pos > 30) break;
}
$faq = [
    ['How do I take a test?', 'Choose an exam group and exam, open a test to read its details and instructions, tick the agreement box and press Start. The timer begins when the test opens.'],
    ['Do I need to log in?', 'You may be asked to log in or create an account before a test starts. Use the Login option in the page header.'],
    ['How long does a test take?', 'Every test shows its own duration and number of questions on the card and in the details window. The timer starts when you begin and keeps running.'],
    ['Can I pause or refresh during a test?', 'Please complete each test in one session. Do not refresh the page or close the tab while the test is running.'],
    ['Will I see the correct answers afterwards?', 'It depends on the test. The details window tells you whether answers are shown after you finish.'],
    ['Are all tests free?', 'Each test is marked Free or Paid. Use the Free / Paid filter to see only the ones you want.'],
];
$ld = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'ItemList',
            'name' => $h1,
            'itemListElement' => $ldItems,
        ],
        [
            '@type' => 'FAQPage',
            'mainEntity' => array_map(function ($f) {
                return [
                    '@type' => 'Question',
                    'name' => $f[0],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]],
                ];
            }, $faq),
        ],
    ],
];

// Data for the details window (JavaScript)
$jsExams = [];
foreach ($exams as $e) {
    $jsExams[$e['id']] = [
        'id' => $e['id'],
        'name' => $e['name'],
        'group' => $e['group'],
        'master' => $e['master'],
        'duration' => $e['duration'],
        'questions' => $e['questions'],
        'cats' => array_map(function ($c) {
            return ['name' => $c['name'], 'count' => (int)$c['count']];
        }, $e['cats']),
        'langs' => $e['langs'],
        'paid' => $e['paid'],
        'restricted' => $e['restricted'],
        'showAnswer' => $e['showAnswer'],
        'sectionWise' => $e['sectionWise'],
        'masteryScore' => $e['masteryScore'],
        'isCertification' => $e['isCertification'],
        'created' => $e['created'],
        'takers' => $e['stats']['takers'],
        'attempts' => $e['stats']['attempts'],
        'passPct' => $e['stats']['passPct'],
        'rating' => $e['stats']['rating'],
        'ratings' => $e['stats']['ratings'],
        'people' => xp_people($e['stats'], 'in-modal'),
    ];
}
$jsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
?>
<?php

$date = date('Y-m-d H:i:s');
$login_failed_dialog = "";

// Function to generate a 12-digit random user ID
function generateUserId()
{
    return str_pad(mt_rand(0, 999999999999), 12, '0', STR_PAD_LEFT);
}

require_once __DIR__ . "/../../util/auth_guard.php";

// After login, and on each visit while logged in: send the person to change their password when it is due.
// $justLoggedIn records the login once (it used to be written on every visit).
function afterLogin($con, $date, bool $justLoggedIn = false)
{
    if (!isset($_SESSION['eid']) || !isset($_SESSION['user_type'])) {
        header("Location: index.php");
        exit;
    }

    $user_id = (string) $_SESSION['eid'];
    $table = match ($_SESSION['user_type']) {
        'iexplore' => "test_users WHERE email = $1",
        'rssi-member' => "rssimyaccount_members WHERE email = $1",
        'tap' => "signup WHERE email = $1 AND is_active = true",
        default => null,
    };
    if (!$table) {
        header("Location: error.php?message=Invalid user type");
        exit;
    }

    $result = pg_query_params($con, "SELECT password_updated_by, password_updated_on, default_pass_updated_on FROM $table", [$user_id]);
    if (!$result) {
        header("Location: error.php?message=Database query failed");
        exit;
    }
    $row = pg_fetch_row($result);
    if (!$row) {
        header("Location: error.php?message=No data found");
        exit;
    }

    if ($justLoggedIn) ag_log_login($con, $user_id);

    // Check if password reset is required
    passwordCheck($row[0], $row[1], $row[2]);
}

// Keep the iExplore copy of a staff member or applicant (test_users) up to date
function syncTestUser($con, string $email, string $name, string $type, ?string $contact, string $date): void
{
    $r = pg_query_params($con, "SELECT id FROM test_users WHERE email = $1", [$email]);
    $tu = $r ? pg_fetch_assoc($r) : null;
    if (!$tu) {
        pg_query_params($con, "INSERT INTO test_users (id, name, email, user_type, contact, created_at) VALUES ($1, $2, $3, $4, $5, $6)",
            [generateUserId(), $name, $email, $type, $contact, $date]);
    } else {
        pg_query_params($con, "UPDATE test_users SET name = $1, user_type = $2, contact = $3 WHERE id = $4", [$name, $type, $contact, $tu['id']]);
    }
}

// Function to handle login
function checkLogin($con, $date)
{
    global $login_failed_dialog;

    $username = trim((string) ($_POST['eid'] ?? ''));
    $password = (string) ($_POST['pass'] ?? '');
    $account = 'iexplore:' . strtolower($username);

    if ($username === '' || $password === '') {
        $login_failed_dialog = "Enter your email and password.";
        return;
    }
    if ($msg = ag_login_blocked($con, $account)) {
        $login_failed_dialog = $msg;
        return;
    }

    // Who this is: RSSI staff first, then applicants, then people who signed up on iExplore
    $sources = [
        ['rssi-member', "SELECT password, absconding, fullname AS name, email, phone AS contact FROM rssimyaccount_members WHERE email = $1"],
        ['tap', "SELECT password, absconding, applicant_name AS name, email, telephone AS contact FROM signup WHERE email = $1 AND is_active = true"],
        ['iexplore', "SELECT password, absconding, name, email, contact FROM test_users WHERE email = $1"],
    ];
    foreach ($sources as [$type, $sql]) {
        $result = pg_query_params($con, $sql, [$username]);
        $user = $result ? pg_fetch_assoc($result) : null;
        if (!$user || $user['password'] === null || !password_verify($password, $user['password'])) continue;

        if (!empty($user['absconding'])) {
            $login_failed_dialog = "Your account has been flagged as inactive. Please contact support.";
            return;
        }
        if ($type !== 'iexplore') syncTestUser($con, $user['email'], (string) $user['name'], $type, $user['contact'], $date);

        ag_clear($con, $account, 'password');
        session_regenerate_id(true);
        $_SESSION['eid'] = $type === 'rssi-member' ? $user['email'] : $username;
        $_SESSION['user_type'] = $type;
        afterLogin($con, $date, true);
        return;
    }

    ag_login_failed($con, $account);
    $login_failed_dialog = "Incorrect username or password.";
}

// Handle login request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    checkLogin($con, $date);
}

// Redirect logged-in users
if (isLoggedIn("eid")) {
    afterLogin($con, $date);
}
$xp_loggedIn = (bool)isLoggedIn("eid");
?>
<?php
// Check if the form is submitted with the correct identifier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_identifier']) && $_POST['form_identifier'] === 'forgot_password_form') {
    $email = $_POST['reset_username'];

    // Validate email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo "<script>alert('Invalid email address.');</script>";
        exit;
    }

    // Check if the email exists in the database
    try {
        // Query to check if the email exists and fetch the user's name
        $query = "SELECT name FROM test_users WHERE email = $1";
        $stmt = pg_prepare($con, "check_email", $query);
        $result = pg_execute($con, "check_email", array($email));

        if (pg_num_rows($result) > 0) {
            // Fetch the user's name
            $row = pg_fetch_assoc($result);
            $name = $row['name'];
            $reset_auth_code_timestamp = date('Y-m-d H:i:s');

            // Generate a 20-character random alphanumeric string
            $reset_auth_code = bin2hex(random_bytes(10)); // 10 bytes = 20 hexadecimal characters

            // Update the reset_auth_code column in the database
            $update_query = "UPDATE test_users SET reset_auth_code = $1, reset_auth_code_timestamp=$3 WHERE email = $2";
            $update_stmt = pg_prepare($con, "update_reset_auth_code", $update_query);
            $update_result = pg_execute($con, "update_reset_auth_code", array($reset_auth_code, $email, $reset_auth_code_timestamp));

            // Check if the update was successful
            if ($update_result && pg_affected_rows($update_result) > 0) {
                // Prepare email data
                $email_data = [
                    "name" => $name, // User's name fetched from the database
                    "reset_auth_code" => $reset_auth_code, // Generated reset auth code
                    "now" => date("d/m/Y g:i a", strtotime($reset_auth_code_timestamp)), // Format the future date, // Current date and time
                ];

                // Send email
                if (!empty($email)) {
                    sendEmail("forgot_pass_link", $email_data, $email, false);
                }

                echo "<script>alert('A password reset link has been sent to your email address. Please check your inbox.');</script>";
            } else {
                echo "<script>alert('Failed to update the reset auth code. Please try again.');</script>";
            }
        } else {
            echo "<script>alert('No account found with this email address. Please enter a valid username.');</script>";
        }
    } catch (Exception $e) {
        echo "<script>alert('Database error: " . addslashes($e->getMessage()) . "');</script>";
    }
}
?>

<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());

        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= xp_h($pageTitle) ?></title>
    <meta name="description" content="<?= xp_h($metaDescription) ?>">
    <link rel="canonical" href="<?= xp_h($canonical) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= xp_h($pageTitle) ?>">
    <meta property="og:description" content="<?= xp_h($metaDescription) ?>">
    <meta property="og:url" content="<?= xp_h($canonical) ?>">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= xp_h($pageTitle) ?>">
    <meta name="twitter:description" content="<?= xp_h($metaDescription) ?>">
    <script type="application/ld+json">
        <?= json_encode($ld, $jsFlags) ?>
    </script>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>

    <style>
        :root {
            --xp-primary: #4f46e5;
            --xp-primary-dark: #3730a3;
            --xp-ink: #111827;
            --xp-muted: #6b7280;
            --xp-line: #e5e7eb;
            --xp-soft: #f5f6fb;
            --xp-green: #059669;
            --xp-amber: #b45309;
        }

        body {
            font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            color: var(--xp-ink);
        }

        /* ---------- Hero ---------- */
        .xp-hero {
            background: linear-gradient(135deg, #1e1b4b 0%, #3730a3 55%, #4f46e5 100%);
            color: #fff;
            padding: 3rem 0 2.5rem;
        }

        .xp-hero h1 {
            font-weight: 700;
            font-size: clamp(1.75rem, 4vw, 2.6rem);
            line-height: 1.2;
        }

        .xp-hero .lead {
            color: #e0e7ff;
            font-weight: 300;
            max-width: 46rem;
        }

        .xp-search {
            background: #fff;
            border-radius: 999px;
            padding: .35rem .35rem .35rem 1.1rem;
            display: flex;
            align-items: center;
            gap: .5rem;
            box-shadow: 0 10px 30px rgba(17, 24, 39, .25);
            max-width: 40rem;
        }

        .xp-search i {
            color: var(--xp-muted);
        }

        .xp-search input {
            border: 0;
            outline: 0;
            flex: 1;
            min-width: 0;
            font-size: 1rem;
            padding: .5rem 0;
            background: transparent;
        }

        .xp-stats {
            display: flex;
            flex-wrap: wrap;
            gap: .5rem 1.75rem;
            margin-top: 1.25rem;
            color: #c7d2fe;
            font-size: .9rem;
        }

        .xp-stats strong {
            color: #fff;
            font-size: 1.15rem;
            margin-right: .25rem;
        }

        .xp-tiles-title {
            margin: 2rem 0 .75rem;
            font-size: .85rem;
            letter-spacing: .06em;
            text-transform: uppercase;
            color: #c7d2fe;
        }

        .xp-tiles {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: .75rem;
        }

        .xp-tile {
            background: rgba(255, 255, 255, .1);
            border: 1px solid rgba(255, 255, 255, .22);
            color: #fff;
            border-radius: 14px;
            padding: .85rem 1rem;
            text-align: left;
            transition: background .15s, transform .15s;
        }

        .xp-tile:hover {
            background: rgba(255, 255, 255, .2);
            transform: translateY(-2px);
        }

        .xp-tile.active {
            background: #fff;
            color: var(--xp-primary-dark);
        }

        .xp-tile i {
            font-size: 1.4rem;
            display: block;
            margin-bottom: .25rem;
        }

        .xp-tile .name {
            font-weight: 600;
            font-size: .95rem;
            line-height: 1.2;
        }

        .xp-tile .count {
            font-size: .78rem;
            opacity: .8;
        }

        /* ---------- How it works ---------- */
        .xp-steps {
            background: var(--xp-soft);
            border-bottom: 1px solid var(--xp-line);
        }

        .xp-step {
            display: flex;
            gap: .85rem;
            align-items: flex-start;
            padding: 1rem 0;
        }

        .xp-step .num {
            flex: 0 0 2.2rem;
            height: 2.2rem;
            border-radius: 50%;
            background: var(--xp-primary);
            color: #fff;
            display: grid;
            place-items: center;
            font-weight: 600;
        }

        .xp-step h2 {
            font-size: 1rem;
            margin: 0 0 .15rem;
            font-weight: 600;
        }

        .xp-step p {
            margin: 0;
            font-size: .88rem;
            color: var(--xp-muted);
        }

        /* ---------- Results area ---------- */
        .xp-section {
            padding: 2.25rem 0;
            scroll-margin-top: 70px;
        }

        .xp-filter-card {
            background: #fff;
            border: 1px solid var(--xp-line);
            border-radius: 16px;
            padding: 1.1rem;
        }

        @media (min-width: 992px) {
            #xpFilters {
                position: sticky;
                top: 80px;
            }
        }

        .xp-filter-card h3 {
            font-size: .82rem;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: var(--xp-muted);
            margin: 1.1rem 0 .5rem;
        }

        .xp-filter-card h3:first-child {
            margin-top: 0;
        }

        .xp-scroll {
            max-height: 190px;
            overflow: auto;
            padding-right: .25rem;
        }

        .xp-check-count {
            color: var(--xp-muted);
            font-size: .78rem;
            margin-left: .25rem;
        }

        .xp-toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
            align-items: center;
            justify-content: space-between;
            margin-bottom: .75rem;
        }

        .xp-chips {
            display: flex;
            flex-wrap: wrap;
            gap: .4rem;
            margin-bottom: 1rem;
        }

        .xp-chip {
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            background: #eef2ff;
            color: var(--xp-primary-dark);
            border: 0;
            border-radius: 999px;
            padding: .25rem .7rem;
            font-size: .82rem;
        }

        .xp-chip:hover {
            background: #e0e7ff;
        }

        .xp-master-chip {
            border: 1px solid var(--xp-line);
            background: #fff;
            border-radius: 999px;
            padding: .3rem .85rem;
            font-size: .85rem;
            color: var(--xp-ink);
        }

        .xp-master-chip:hover {
            border-color: var(--xp-primary);
            color: var(--xp-primary);
        }

        .xp-master-chip.active {
            background: var(--xp-primary);
            border-color: var(--xp-primary);
            color: #fff;
        }

        .xp-master-chip small {
            opacity: .7;
        }

        /* ---------- Exam card ---------- */
        .xp-card {
            height: 100%;
            display: flex;
            flex-direction: column;
            background: #fff;
            border: 1px solid var(--xp-line);
            border-radius: 16px;
            padding: 1.1rem;
            transition: box-shadow .15s, transform .15s, border-color .15s;
        }

        .xp-card:hover {
            box-shadow: 0 10px 28px rgba(79, 70, 229, .12);
            border-color: #c7d2fe;
            transform: translateY(-2px);
        }

        .xp-pills {
            display: flex;
            flex-wrap: wrap;
            gap: .35rem;
            margin-bottom: .6rem;
        }

        .xp-pill {
            font-size: .72rem;
            font-weight: 500;
            padding: .15rem .55rem;
            border-radius: 999px;
            background: #eef2ff;
            color: var(--xp-primary-dark);
            white-space: nowrap;
        }

        .xp-pill.master {
            background: #ecfeff;
            color: #0e7490;
        }

        .xp-pill.free {
            background: #ecfdf5;
            color: var(--xp-green);
        }

        .xp-pill.paid {
            background: #fffbeb;
            color: var(--xp-amber);
        }

        .xp-pill.cert {
            background: #f3e8ff;
            color: #6b21a8;
        }

        .xp-pill.section {
            background: #e0f2fe;
            color: #0369a1;
        }

        .xp-pill.new {
            background: #fef2f2;
            color: #b91c1c;
        }

        .xp-pill.popular {
            background: #fff7ed;
            color: #c2410c;
        }

        .xp-pill.lang {
            background: #f3f4f6;
            color: #374151;
        }

        .xp-title {
            font-size: 1.05rem;
            font-weight: 600;
            line-height: 1.35;
            margin: 0 0 .75rem;
        }

        .xp-meta {
            display: flex;
            flex-wrap: wrap;
            gap: .4rem 1.1rem;
            list-style: none;
            padding: 0;
            margin: 0 0 .75rem;
            font-size: .88rem;
            color: #374151;
        }

        .xp-meta i {
            color: var(--xp-primary);
            margin-right: .3rem;
        }

        .xp-people { display: flex; align-items: center; flex-wrap: nowrap; white-space: nowrap; gap: .5rem; font-size: .82rem; color: #4b5563; margin: 0 0 .85rem; min-height: 30px; }
        .xp-people.none { color: var(--xp-muted); }
        .xp-people.none i { color: #d97706; }
        .xp-faces { display: inline-flex; }
        .xp-face { position: relative; width: 28px; height: 28px; border-radius: 50%; border: 2px solid #fff; margin-left: -8px; display: inline-flex; align-items: center; justify-content: center; font-size: .62rem; font-weight: 700; color: #334155; overflow: hidden; box-shadow: 0 0 0 1px #e5e7eb; }
        .xp-face:first-child { margin-left: 0; }
        .xp-face img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .xp-face.more { background: #eef2ff; color: #3730a3; font-size: .6rem; }
        .xp-people-txt strong { color: #111827; }
        .xp-rate { margin-left: auto; color: #92400e; background: #fef3c7; border-radius: 20px; padding: 1px 8px; font-weight: 600; }
        .xp-rate i { color: #f59e0b; margin-right: 3px; font-size: .75rem; }
        .xp-people.in-modal { margin: 0; font-size: .9rem; }
        .xp-people.in-modal .xp-face { width: 34px; height: 34px; font-size: .7rem; }
        .xp-people-facts { font-size: .8rem; color: var(--xp-muted); margin-top: .35rem; }

        .xp-topics {
            font-size: .8rem;
            color: var(--xp-muted);
            margin-bottom: 1rem;
            flex: 1;
        }

        .btn-xp {
            background: var(--xp-primary);
            border-color: var(--xp-primary);
            color: #fff;
            font-weight: 500;
            border-radius: 10px;
        }

        .btn-xp:hover {
            background: var(--xp-primary-dark);
            border-color: var(--xp-primary-dark);
            color: #fff;
        }

        .xp-empty {
            text-align: center;
            padding: 3rem 1rem;
            color: var(--xp-muted);
        }

        .xp-empty i {
            font-size: 3rem;
            color: #c7d2fe;
        }

        /* ---------- Details window ---------- */
        .xp-modal-head {
            background: linear-gradient(135deg, #3730a3, #4f46e5);
            color: #fff;
        }

        .xp-fact {
            border: 1px solid var(--xp-line);
            border-radius: 12px;
            padding: .7rem .5rem;
            text-align: center;
            height: 100%;
        }

        .xp-fact .label {
            font-size: .75rem;
            color: var(--xp-muted);
        }

        .xp-fact .value {
            font-weight: 600;
            font-size: 1.05rem;
        }

        .xp-bar {
            height: 6px;
            border-radius: 99px;
            background: #eef2ff;
            overflow: hidden;
        }

        .xp-bar span {
            display: block;
            height: 100%;
            background: var(--xp-primary);
        }

        .xp-instr h4 {
            font-size: .95rem;
            font-weight: 600;
            margin: 1rem 0 .4rem;
        }

        .xp-instr ul {
            padding-left: 1.1rem;
            margin: 0;
            font-size: .9rem;
            color: #374151;
        }

        .xp-instr li {
            margin-bottom: .25rem;
        }

        /* ---------- FAQ ---------- */
        .xp-faq .accordion-button {
            font-weight: 500;
        }

        .xp-faq .accordion-button:not(.collapsed) {
            background: #eef2ff;
            color: var(--xp-primary-dark);
        }
    </style>
</head>

<body>
    <?php include 'header.php'; ?>

    <!-- ============================ HERO ============================ -->
    <section class="xp-hero" aria-labelledby="xpTitle">
        <div class="container">
            <h1 id="xpTitle"><?= xp_h($h1) ?></h1>
            <p class="lead mb-4">
                Pick your exam, see exactly what a test contains &mdash; duration, number of questions and topics &mdash; and start practising in a few clicks.
            </p>

            <form class="xp-search" role="search" onsubmit="return false;">
                <i class="bi bi-search"></i>
                <input type="search" id="heroSearch" placeholder="Search an exam, e.g. SBI PO, UPSC, SSC CGL, reasoning..." aria-label="Search tests" autocomplete="off">
                <button type="button" class="btn btn-xp rounded-pill px-4" id="heroSearchBtn">Search</button>
            </form>

            <div class="xp-stats" aria-label="Portal at a glance">
                <span><strong><?= (int)$totalExams ?></strong>practice tests</span>
                <span><strong><?= (int)$masterTotal ?></strong>exams</span>
                <span><strong><?= (int)$groupTotal ?></strong>exam groups</span>
                <span><strong><?= number_format($totalQuestions) ?></strong>questions</span>
                <?php if ($xpLearners > 0) : ?><span><strong><?= number_format($xpLearners) ?></strong>learners</span><?php endif; ?>
                <?php if ($xpAttempts > 0) : ?><span><strong><?= number_format($xpAttempts) ?></strong>tests taken</span><?php endif; ?>
            </div>

            <?php if ($groupList) : ?>
                <p class="xp-tiles-title">Browse by exam group</p>
                <div class="xp-tiles">
                    <?php foreach ($groupList as $g) : ?>
                        <button type="button" class="xp-tile" data-group="<?= (int)$g['id'] ?>" aria-pressed="false">
                            <i class="bi <?= xp_icon($g['name']) ?>"></i>
                            <span class="name"><?= xp_h($g['name']) ?></span>
                            <span class="count d-block"><?= (int)$g['count'] ?> test<?= $g['count'] == 1 ? '' : 's' ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ======================== HOW IT WORKS ======================== -->
    <section class="xp-steps" aria-label="How it works">
        <div class="container">
            <div class="row">
                <div class="col-md-4">
                    <div class="xp-step">
                        <span class="num">1</span>
                        <div>
                            <h2>Find your exam</h2>
                            <p>Search or use the filters: exam group, exam, topic, language, duration, free or paid.</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="xp-step">
                        <span class="num">2</span>
                        <div>
                            <h2>Read the details</h2>
                            <p>Open a test to see its duration, questions, topic split and the rules before you begin.</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="xp-step">
                        <span class="num">3</span>
                        <div>
                            <h2>Start the test</h2>
                            <p>Agree to the rules and press Start. The timer begins as soon as the test opens.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ========================= RESULTS ========================= -->
    <main class="container xp-section" id="tests">
        <div class="row g-4">

            <!-- Filters (sidebar on desktop, slide-in panel on mobile) -->
            <div class="col-lg-3">
                <button class="btn btn-outline-secondary d-lg-none w-100 mb-1" type="button" data-bs-toggle="offcanvas" data-bs-target="#xpFilters" aria-controls="xpFilters">
                    <i class="bi bi-funnel me-1"></i> Filters <span class="badge text-bg-primary ms-1" id="xpFilterCount" hidden></span>
                </button>

                <aside class="offcanvas-lg offcanvas-start" tabindex="-1" id="xpFilters" aria-labelledby="xpFiltersLabel">
                    <div class="offcanvas-header">
                        <h2 class="offcanvas-title h5" id="xpFiltersLabel">Filters</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#xpFilters" aria-label="Close"></button>
                    </div>
                    <div class="offcanvas-body d-block">
                        <div class="xp-filter-card">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong><i class="bi bi-funnel me-2"></i>Filters</strong>
                                <button type="button" class="btn btn-link btn-sm p-0" id="xpClearAll">Clear all</button>
                            </div>

                            <h3>Exam group</h3>
                            <select id="fGroup" class="form-select form-select-sm" aria-label="Exam group"></select>

                            <h3>Exam</h3>
                            <select id="fMaster" class="form-select form-select-sm" aria-label="Exam"></select>

                            <?php if ($catMap) : ?>
                                <h3>Topics</h3>
                                <div class="xp-scroll">
                                    <?php foreach ($catMap as $c) : ?>
                                        <div class="form-check">
                                            <input class="form-check-input xp-cat" type="checkbox" value="<?= (int)$c['id'] ?>" id="cat<?= (int)$c['id'] ?>">
                                            <label class="form-check-label" for="cat<?= (int)$c['id'] ?>"><?= xp_h($c['name']) ?><span class="xp-check-count">(<?= (int)$c['count'] ?>)</span></label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($langMap) : ?>
                                <h3>Language</h3>
                                <?php $li = 0;
                                foreach ($langMap as $lang => $cnt) : $li++; ?>
                                    <div class="form-check">
                                        <input class="form-check-input xp-lang" type="checkbox" value="<?= xp_h($lang) ?>" id="lang<?= $li ?>">
                                        <label class="form-check-label" for="lang<?= $li ?>"><?= xp_h($lang) ?><span class="xp-check-count">(<?= (int)$cnt ?>)</span></label>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <h3>Price</h3>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpPrice" id="priceAll" value="" checked><label class="form-check-label" for="priceAll">All</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpPrice" id="priceFree" value="free"><label class="form-check-label" for="priceFree">Free</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpPrice" id="pricePaid" value="paid"><label class="form-check-label" for="pricePaid">Paid</label></div>

                            <h3>Format &amp; type</h3>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="fCert">
                                <label class="form-check-label" for="fCert">Certification course<span class="xp-check-count">(<?= (int)$certCount ?>)</span></label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="fSection">
                                <label class="form-check-label" for="fSection">Section-wise exam<span class="xp-check-count">(<?= (int)$sectionWiseCount ?>)</span></label>
                            </div>

                            <h3>Duration</h3>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpDur" id="durAll" value="" checked><label class="form-check-label" for="durAll">Any</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpDur" id="durLe30" value="le30"><label class="form-check-label" for="durLe30">Up to 30 min</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpDur" id="dur60" value="m60"><label class="form-check-label" for="dur60">31 - 60 min</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpDur" id="dur120" value="m120"><label class="form-check-label" for="dur120">61 - 120 min</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="xpDur" id="durGt120" value="gt120"><label class="form-check-label" for="durGt120">More than 120 min</label></div>
                        </div>

                        <button type="button" class="btn btn-xp w-100 mt-3 d-lg-none" data-bs-dismiss="offcanvas" data-bs-target="#xpFilters">Show results</button>
                    </div>
                </aside>
            </div>

            <!-- Results -->
            <div class="col-lg-9">
                <div class="xp-toolbar">
                    <div>
                        <h2 class="h4 mb-0" id="xpResultsTitle">All tests</h2>
                        <div class="text-muted small" id="xpCount" aria-live="polite"></div>
                    </div>
                    <div class="d-flex gap-2 flex-wrap">
                        <div class="input-group input-group-sm" style="max-width: 15rem;">
                            <span class="input-group-text"><i class="bi bi-search"></i></span>
                            <input type="search" id="searchInput" class="form-control" placeholder="Search tests" aria-label="Search tests" autocomplete="off">
                        </div>
                        <select id="xpSort" class="form-select form-select-sm" style="width:auto;" aria-label="Sort tests">
                            <option value="new">Newest first</option>
                            <option value="pop">Most taken</option>
                            <option value="name">Name A - Z</option>
                            <option value="dur">Shortest first</option>
                            <option value="qs">Most questions</option>
                        </select>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3" id="masterChips" aria-label="Popular exams"></div>
                <div class="xp-chips" id="activeChips"></div>

                <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3" id="examContainer">
                    <?php foreach ($exams as $e) :
                        $catNames = array_map(function ($c) {
                            return $c['name'];
                        }, $e['cats']);
                        $extraTerms = trim(($e['isCertification'] ? 'certification course ' : '') . ($e['sectionWise'] ? 'section-wise section wise' : ''));
                        $search = mb_strtolower($e['name'] . ' ' . $e['master'] . ' ' . $e['group'] . ' ' . implode(' ', $catNames) . ' ' . implode(' ', $e['langs']) . ' ' . $extraTerms, 'UTF-8');
                        $catIds = implode(',', array_map(function ($c) {
                            return (int)$c['id'];
                        }, $e['cats']));
                    ?>
                        <article class="col xp-item" id="exam-<?= $e['id'] ?>"
                            data-id="<?= $e['id'] ?>"
                            data-group="<?= $e['group_id'] ?>"
                            data-master="<?= $e['master_id'] ?>"
                            data-cats="<?= xp_h($catIds) ?>"
                            data-langs="<?= xp_h(implode('|', $e['langs'])) ?>"
                            data-paid="<?= $e['paid'] ? 'true' : 'false' ?>"
                            data-cert="<?= $e['isCertification'] ? 'true' : 'false' ?>"
                            data-section="<?= $e['sectionWise'] ? 'true' : 'false' ?>"
                            data-duration="<?= $e['duration'] ?>"
                            data-questions="<?= $e['questions'] ?>"
                            data-created="<?= $e['ts'] ?>"
                            data-takers="<?= (int)$e['stats']['takers'] ?>"
                            data-name="<?= xp_h(mb_strtolower($e['name'], 'UTF-8')) ?>"
                            data-search="<?= xp_h($search) ?>">
                            <div class="xp-card">
                                <div class="xp-pills">
                                    <span class="xp-pill"><?= xp_h($e['group']) ?></span>
                                    <?php if ($e['master_id']) : ?><span class="xp-pill master"><?= xp_h($e['master']) ?></span><?php endif; ?>
                                    <span class="xp-pill <?= $e['paid'] ? 'paid' : 'free' ?>"><?= $e['paid'] ? 'Paid' : 'Free' ?></span>
                                    <?php if ($e['isCertification']) : ?><span class="xp-pill cert"><i class="bi bi-award me-1"></i>Certification</span><?php endif; ?>
                                    <?php if ($e['sectionWise']) : ?><span class="xp-pill section">Section-wise</span><?php endif; ?>
                                    <?php if ($e['popular']) : ?><span class="xp-pill popular"><i class="bi bi-fire me-1"></i>Popular</span><?php endif; ?>
                                    <?php if ($e['isNew']) : ?><span class="xp-pill new">New</span><?php endif; ?>
                                </div>

                                <h3 class="xp-title"><?= xp_h($e['name']) ?></h3>

                                <ul class="xp-meta" aria-label="Test summary">
                                    <li><i class="bi bi-clock-history"></i><?= (int)$e['duration'] ?> min</li>
                                    <li><i class="bi bi-question-circle"></i><?= (int)$e['questions'] ?> questions</li>
                                    <?php if ($e['langs']) : ?><li><i class="bi bi-translate"></i><?= xp_h(implode(', ', $e['langs'])) ?></li><?php endif; ?>
                                    <?php if ($e['masteryScore'] !== null) : ?><li><i class="bi bi-trophy"></i>Pass: <?= xp_h(rtrim(rtrim(number_format($e['masteryScore'], 2, '.', ''), '0'), '.')) ?>%</li><?php endif; ?>
                                </ul>

                                <p class="xp-topics">
                                    <?php if ($catNames) : ?>
                                        <strong><?= $e['sectionWise'] ? 'Sections:' : 'Topics:' ?></strong> <?= xp_h(implode(', ', array_slice($catNames, 0, 3))) ?><?= count($catNames) > 3 ? ' +' . (count($catNames) - 3) . ' more' : '' ?>
                                    <?php else : ?>
                                        &nbsp;
                                    <?php endif; ?>
                                </p>

                                <?= xp_people($e['stats']) ?>

                                <button type="button" class="btn btn-xp w-100 xp-open" data-exam-id="<?= $e['id'] ?>">
                                    View details &amp; start <i class="bi bi-arrow-right ms-1"></i>
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <!-- Empty state -->
                <div class="xp-empty" id="xpEmpty" hidden>
                    <i class="bi bi-search"></i>
                    <h3 class="h5 mt-2" id="xpEmptyTitle">No tests match your filters</h3>
                    <p class="mb-3">Try removing a filter or searching with a different word.</p>
                    <button type="button" class="btn btn-xp" id="xpEmptyClear">Clear all filters</button>
                </div>

                <div class="text-center mt-4">
                    <button type="button" class="btn btn-outline-primary px-4" id="xpMore" hidden>Show more tests</button>
                </div>
            </div>
        </div>
    </main>

    <!-- =========================== FAQ =========================== -->
    <section class="xp-section bg-light xp-faq" aria-labelledby="faqTitle">
        <div class="container" style="max-width: 860px;">
            <h2 class="h4 mb-3" id="faqTitle">Frequently asked questions</h2>
            <div class="accordion" id="faqAccordion">
                <?php foreach ($faq as $i => $f) : ?>
                    <div class="accordion-item">
                        <h3 class="accordion-header">
                            <button class="accordion-button <?= $i ? 'collapsed' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#faq<?= $i ?>" aria-expanded="<?= $i ? 'false' : 'true' ?>" aria-controls="faq<?= $i ?>">
                                <?= xp_h($f[0]) ?>
                            </button>
                        </h3>
                        <div id="faq<?= $i ?>" class="accordion-collapse collapse <?= $i ? '' : 'show' ?>" data-bs-parent="#faqAccordion">
                            <div class="accordion-body"><?= xp_h($f[1]) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <?php include 'footer.php'; ?>

    <!-- ===================== TEST DETAILS WINDOW ===================== -->
    <div class="modal fade" id="xpExamModal" tabindex="-1" aria-labelledby="xpExamTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header xp-modal-head">
                    <div>
                        <div class="small opacity-75" id="xpExamCrumb"></div>
                        <h2 class="modal-title h5 mb-0" id="xpExamTitle"></h2>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3" id="xpFacts"></div>
                    <div id="xpPeople" class="mb-3"></div>

                    <div id="xpNotes"></div>

                    <div id="xpCatsWrap" class="mb-3">
                        <h3 class="h6" id="xpCatsTitle"><i class="bi bi-diagram-3 me-2"></i>What the test covers</h3>
                        <div id="xpCats"></div>
                    </div>

                    <div class="xp-instr">
                        <h3 class="h6"><i class="bi bi-list-task me-2"></i>Instructions</h3>
                        <h4>Before you start</h4>
                        <ul>
                            <li>Use a stable internet connection and keep your device charged.</li>
                            <li>Choose a quiet place. Complete the test in one session.</li>
                            <li>Keep this window open; the timer starts the moment the test begins.</li>
                        </ul>
                        <h4>During the test</h4>
                        <ul>
                            <li>Do not refresh the page, press the back button or close the tab.</li>
                            <li>Read every question and all options carefully before answering.</li>
                            <li>Keep an eye on the timer and submit before the time is over.</li>
                        </ul>
                        <h4>After the test</h4>
                        <ul id="xpAfter"></ul>
                    </div>

                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" id="xpAgree">
                        <label class="form-check-label" for="xpAgree">I have read the instructions and agree to the assessment rules.</label>
                    </div>
                    <div class="small text-muted mt-2" id="xpLoginHint" hidden>
                        You may be asked to log in before the test starts.
                        <a href="#" id="xpLoginLink">Log in now</a>
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-light" id="xpShare"><i class="bi bi-share me-1"></i><span id="xpShareText">Share</span></button>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-xp" id="xpStart" disabled>Start test <i class="bi bi-arrow-right ms-1"></i></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <!-- ============================ PAGE SCRIPT ============================ -->
    <script>
        (function() {
            const EXAMS = <?= json_encode($jsExams, $jsFlags) ?>;
            const GROUPS = <?= json_encode($groupList, $jsFlags) ?>;
            const LOGGED_IN = <?= $xp_loggedIn ? 'true' : 'false' ?>;
            const PAGE_SIZE = 12;

            const $ = (s, r) => (r || document).querySelector(s);
            const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
            const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            } [c]));
            const formatScore = v => v == null ? '' : Number(v).toString() + '%';

            const items = $$('.xp-item');
            const container = $('#examContainer');
            const allMasters = [];
            GROUPS.forEach(g => g.masters.forEach(m => allMasters.push({
                id: String(m.id),
                name: m.name,
                count: m.count,
                group: String(g.id)
            })));

            const state = {
                q: '',
                group: '',
                master: '',
                cats: new Set(),
                langs: new Set(),
                price: '',
                cert: false,
                section: false,
                dur: '',
                sort: 'new'
            };
            let shown = PAGE_SIZE;

            const DUR_LABEL = {
                le30: 'Up to 30 min',
                m60: '31 - 60 min',
                m120: '61 - 120 min',
                gt120: 'More than 120 min'
            };

            // ---------- helpers ----------
            function groupName(id) {
                const g = GROUPS.find(x => String(x.id) === String(id));
                return g ? g.name : '';
            }

            function masterName(id) {
                const m = allMasters.find(x => x.id === String(id));
                return m ? m.name : '';
            }

            function durOk(n) {
                switch (state.dur) {
                    case 'le30':
                        return n <= 30;
                    case 'm60':
                        return n > 30 && n <= 60;
                    case 'm120':
                        return n > 60 && n <= 120;
                    case 'gt120':
                        return n > 120;
                    default:
                        return true;
                }
            }

            function matches(el) {
                const d = el.dataset;
                if (state.group && d.group !== state.group) return false;
                if (state.master && d.master !== state.master) return false;
                if (state.cats.size) {
                    const c = d.cats.split(',').filter(Boolean);
                    if (!Array.from(state.cats).some(x => c.includes(x))) return false;
                }
                if (state.langs.size) {
                    const l = d.langs.split('|').filter(Boolean);
                    if (!Array.from(state.langs).some(x => l.includes(x))) return false;
                }
                if (state.price && d.paid !== (state.price === 'paid' ? 'true' : 'false')) return false;
                if (state.cert && d.cert !== 'true') return false;
                if (state.section && d.section !== 'true') return false;
                if (!durOk(parseInt(d.duration, 10))) return false;
                if (state.q) {
                    const terms = state.q.toLowerCase().split(/\s+/).filter(Boolean);
                    if (!terms.every(t => d.search.includes(t))) return false;
                }
                return true;
            }

            function sorter() {
                switch (state.sort) {
                    case 'name':
                        return (a, b) => a.dataset.name.localeCompare(b.dataset.name);
                    case 'dur':
                        return (a, b) => a.dataset.duration - b.dataset.duration || a.dataset.name.localeCompare(b.dataset.name);
                    case 'qs':
                        return (a, b) => b.dataset.questions - a.dataset.questions;
                    case 'pop':
                        return (a, b) => b.dataset.takers - a.dataset.takers || b.dataset.created - a.dataset.created;
                    default:
                        return (a, b) => b.dataset.created - a.dataset.created;
                }
            }

            // ---------- filter UI ----------
            function fillGroupSelect() {
                const s = $('#fGroup');
                s.innerHTML = '<option value="">All exam groups</option>' +
                    GROUPS.map(g => `<option value="${g.id}">${esc(g.name)} (${g.count})</option>`).join('');
                s.value = state.group;
            }

            function fillMasterSelect() {
                const s = $('#fMaster');
                let html = '<option value="">All exams</option>';
                if (state.group) {
                    const g = GROUPS.find(x => String(x.id) === state.group);
                    if (g) html += g.masters.map(m => `<option value="${m.id}">${esc(m.name)} (${m.count})</option>`).join('');
                } else {
                    html += GROUPS.map(g => `<optgroup label="${esc(g.name)}">` +
                        g.masters.map(m => `<option value="${m.id}">${esc(m.name)} (${m.count})</option>`).join('') + '</optgroup>').join('');
                }
                s.innerHTML = html;
                s.value = state.master;
            }

            function renderMasterChips() {
                const box = $('#masterChips');
                let list;
                let label;
                if (state.group) {
                    const g = GROUPS.find(x => String(x.id) === state.group);
                    list = g ? g.masters.map(m => ({
                        id: String(m.id),
                        name: m.name,
                        count: m.count
                    })) : [];
                    label = 'Exams in ' + groupName(state.group);
                } else {
                    list = allMasters.filter(m => m.id !== '0').sort((a, b) => b.count - a.count).slice(0, 10);
                    label = 'Popular exams';
                }
                if (list.length < 2) {
                    box.innerHTML = '';
                    return;
                }
                box.innerHTML = '<span class="text-muted small align-self-center me-1">' + esc(label) + ':</span>' +
                    list.map(m => `<button type="button" class="xp-master-chip ${state.master === m.id ? 'active' : ''}" data-master="${m.id}">${esc(m.name)} <small>${m.count}</small></button>`).join('');
            }

            function renderTiles() {
                $$('.xp-tile').forEach(t => {
                    const on = t.dataset.group === state.group;
                    t.classList.toggle('active', on);
                    t.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
            }

            function renderActiveChips() {
                const chips = [];
                if (state.group) chips.push(['group', 'Group: ' + groupName(state.group)]);
                if (state.master) chips.push(['master', 'Exam: ' + masterName(state.master)]);
                state.cats.forEach(c => {
                    const l = $('label[for="cat' + c + '"]');
                    chips.push(['cat:' + c, 'Topic: ' + (l ? l.firstChild.textContent : c)]);
                });
                state.langs.forEach(l => chips.push(['lang:' + l, 'Language: ' + l]));
                if (state.price) chips.push(['price', state.price === 'paid' ? 'Paid' : 'Free']);
                if (state.cert) chips.push(['cert', 'Certification course']);
                if (state.section) chips.push(['section', 'Section-wise']);
                if (state.dur) chips.push(['dur', DUR_LABEL[state.dur]]);
                if (state.q) chips.push(['q', 'Search: "' + state.q + '"']);

                $('#activeChips').innerHTML = chips.map(c =>
                    `<button type="button" class="xp-chip" data-remove="${esc(c[0])}" aria-label="Remove filter ${esc(c[1])}">${esc(c[1])} <i class="bi bi-x-lg"></i></button>`).join('');

                const badge = $('#xpFilterCount');
                const n = chips.filter(c => c[0] !== 'q').length;
                badge.textContent = n;
                badge.hidden = n === 0;
                return chips.length;
            }

            // ---------- main render ----------
            function apply(resetPage) {
                if (resetPage) shown = PAGE_SIZE;
                const matched = items.filter(matches).sort(sorter());
                const matchedSet = new Set(matched);

                // keep DOM order = sort order (matching first)
                const frag = document.createDocumentFragment();
                matched.forEach(el => frag.appendChild(el));
                items.filter(el => !matchedSet.has(el)).forEach(el => frag.appendChild(el));
                container.appendChild(frag);

                matched.forEach((el, i) => el.classList.toggle('d-none', i >= shown));
                items.forEach(el => {
                    if (!matchedSet.has(el)) el.classList.add('d-none');
                });

                const visible = Math.min(shown, matched.length);
                $('#xpCount').textContent = matched.length ?
                    `Showing ${visible} of ${matched.length} test${matched.length === 1 ? '' : 's'}` :
                    'No tests found';
                $('#xpMore').hidden = matched.length <= shown;
                $('#xpEmpty').hidden = matched.length !== 0;

                let title = 'All tests';
                if (state.master) title = masterName(state.master) + ' tests';
                else if (state.group) title = groupName(state.group) + ' tests';
                $('#xpResultsTitle').textContent = title;

                renderTiles();
                renderMasterChips();
                renderActiveChips();
                writeUrl();
            }

            // ---------- URL (shareable filters) ----------
            function writeUrl() {
                const p = new URLSearchParams();
                if (state.group) p.set('group', state.group);
                if (state.master) p.set('master', state.master);
                if (state.cats.size) p.set('cat', Array.from(state.cats).join(','));
                if (state.langs.size) p.set('lang', Array.from(state.langs).join(','));
                if (state.price) p.set('price', state.price);
                if (state.cert) p.set('cert', '1');
                if (state.section) p.set('section', '1');
                if (state.dur) p.set('dur', state.dur);
                if (state.q) p.set('q', state.q);
                if (state.sort !== 'new') p.set('sort', state.sort);
                const qs = p.toString();
                history.replaceState(null, '', location.pathname + (qs ? '?' + qs : '') + location.hash);
            }

            function readUrl() {
                const p = new URLSearchParams(location.search);
                const m = p.get('master') || '';
                const g = p.get('group') || '';
                if (m && allMasters.some(x => x.id === m)) {
                    state.master = m;
                    state.group = allMasters.find(x => x.id === m).group;
                } else if (g && GROUPS.some(x => String(x.id) === g)) {
                    state.group = g;
                }
                (p.get('cat') || '').split(',').filter(Boolean).forEach(c => state.cats.add(c));
                (p.get('lang') || '').split(',').filter(Boolean).forEach(l => state.langs.add(l));
                state.price = ['free', 'paid'].includes(p.get('price')) ? p.get('price') : '';
                state.cert = p.get('cert') === '1';
                state.section = p.get('section') === '1';
                state.dur = DUR_LABEL[p.get('dur')] ? p.get('dur') : '';
                state.q = p.get('q') || '';
                state.sort = ['new', 'pop', 'name', 'dur', 'qs'].includes(p.get('sort')) ? p.get('sort') : 'new';
            }

            function syncInputs() {
                fillGroupSelect();
                fillMasterSelect();
                $$('.xp-cat').forEach(i => i.checked = state.cats.has(i.value));
                $$('.xp-lang').forEach(i => i.checked = state.langs.has(i.value));
                $$('input[name="xpPrice"]').forEach(i => i.checked = i.value === state.price);
                $('#fCert').checked = state.cert;
                $('#fSection').checked = state.section;
                $$('input[name="xpDur"]').forEach(i => i.checked = i.value === state.dur);
                $('#searchInput').value = state.q;
                $('#heroSearch').value = state.q;
                $('#xpSort').value = state.sort;
            }

            function clearAll() {
                state.q = '';
                state.group = '';
                state.master = '';
                state.cats.clear();
                state.langs.clear();
                state.price = '';
                state.cert = false;
                state.section = false;
                state.dur = '';
                syncInputs();
                apply(true);
            }

            function scrollToResults() {
                $('#tests').scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }

            // ---------- events ----------
            $('#fGroup').addEventListener('change', function() {
                state.group = this.value;
                state.master = '';
                fillMasterSelect();
                apply(true);
            });
            $('#fMaster').addEventListener('change', function() {
                state.master = this.value;
                if (state.master) {
                    const m = allMasters.find(x => x.id === state.master);
                    if (m && state.group !== m.group) {
                        state.group = m.group;
                        $('#fGroup').value = state.group;
                    }
                }
                apply(true);
            });
            $$('.xp-cat').forEach(i => i.addEventListener('change', function() {
                this.checked ? state.cats.add(this.value) : state.cats.delete(this.value);
                apply(true);
            }));
            $$('.xp-lang').forEach(i => i.addEventListener('change', function() {
                this.checked ? state.langs.add(this.value) : state.langs.delete(this.value);
                apply(true);
            }));
            $$('input[name="xpPrice"]').forEach(i => i.addEventListener('change', function() {
                state.price = this.value;
                apply(true);
            }));
            $('#fCert').addEventListener('change', function() {
                state.cert = this.checked;
                apply(true);
            });
            $('#fSection').addEventListener('change', function() {
                state.section = this.checked;
                apply(true);
            });
            $$('input[name="xpDur"]').forEach(i => i.addEventListener('change', function() {
                state.dur = this.value;
                apply(true);
            }));
            $('#xpSort').addEventListener('change', function() {
                state.sort = this.value;
                apply(true);
            });

            let timer;

            function onSearch(value, from) {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    state.q = value.trim();
                    if (from !== 'hero') $('#heroSearch').value = value;
                    if (from !== 'toolbar') $('#searchInput').value = value;
                    apply(true);
                }, 150);
            }
            $('#searchInput').addEventListener('input', e => onSearch(e.target.value, 'toolbar'));
            $('#heroSearch').addEventListener('input', e => onSearch(e.target.value, 'hero'));
            $('#heroSearch').addEventListener('keydown', e => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    state.q = e.target.value.trim();
                    $('#searchInput').value = e.target.value;
                    apply(true);
                    scrollToResults();
                }
            });
            $('#heroSearchBtn').addEventListener('click', () => {
                state.q = $('#heroSearch').value.trim();
                $('#searchInput').value = $('#heroSearch').value;
                apply(true);
                scrollToResults();
            });

            $$('.xp-tile').forEach(t => t.addEventListener('click', function() {
                state.group = state.group === this.dataset.group ? '' : this.dataset.group;
                state.master = '';
                fillGroupSelect();
                fillMasterSelect();
                apply(true);
                scrollToResults();
            }));

            $('#masterChips').addEventListener('click', function(e) {
                const b = e.target.closest('[data-master]');
                if (!b) return;
                const id = b.dataset.master;
                if (state.master === id) {
                    state.master = '';
                } else {
                    state.master = id;
                    state.group = allMasters.find(x => x.id === id).group;
                }
                fillGroupSelect();
                fillMasterSelect();
                apply(true);
            });

            $('#activeChips').addEventListener('click', function(e) {
                const b = e.target.closest('[data-remove]');
                if (!b) return;
                const k = b.dataset.remove;
                if (k === 'group') {
                    state.group = '';
                    state.master = '';
                } else if (k === 'master') state.master = '';
                else if (k.startsWith('cat:')) state.cats.delete(k.slice(4));
                else if (k.startsWith('lang:')) state.langs.delete(k.slice(5));
                else if (k === 'price') state.price = '';
                else if (k === 'cert') state.cert = false;
                else if (k === 'section') state.section = false;
                else if (k === 'dur') state.dur = '';
                else if (k === 'q') state.q = '';
                syncInputs();
                apply(true);
            });

            $('#xpClearAll').addEventListener('click', clearAll);
            $('#xpEmptyClear').addEventListener('click', clearAll);
            $('#xpMore').addEventListener('click', function() {
                shown += PAGE_SIZE;
                apply(false);
            });

            // ---------- details window ----------
            const modalEl = $('#xpExamModal');
            const modal = new bootstrap.Modal(modalEl);
            let current = null;

            function openExam(id, updateHash) {
                const e = EXAMS[id];
                if (!e) return;
                current = e;

                $('#xpExamCrumb').textContent = [e.group, e.master].filter(v => v && v !== 'Other tests').join(' > ');
                $('#xpExamTitle').textContent = e.name;

                const fact = (label, value, icon) => `<div class="col-6 col-md"><div class="xp-fact"><div class="label"><i class="bi ${icon} me-1"></i>${label}</div><div class="value">${value}</div></div></div>`;
                $('#xpFacts').innerHTML =
                    fact('Duration', esc(e.duration) + ' min', 'bi-clock-history') +
                    fact('Questions', esc(e.questions), 'bi-question-circle') +
                    fact('Language', e.langs.length ? esc(e.langs.join(', ')) : '-', 'bi-translate') +
                    fact('Price', e.paid ? 'Paid' : 'Free', 'bi-tag') +
                    (e.masteryScore !== null ? fact('Mastery score', esc(formatScore(e.masteryScore)), 'bi-trophy') : '');
                $('#xpPeople').innerHTML = e.people +
                    (e.attempts ? `<div class="xp-people-facts">${e.attempts.toLocaleString('en-IN')} attempt${e.attempts === 1 ? '' : 's'} so far` +
                        (e.passPct !== null ? ` · ${e.passPct}% passed` : '') +
                        (e.rating !== null ? ` · rated ${e.rating.toFixed(1)} / 5 by ${e.ratings} learners` : '') + '</div>' : '');

                const notes = [];
                if (e.isCertification) {
                    notes.push([
                        'success',
                        'bi-award',
                        'Certification course' + (e.masteryScore !== null ? `: Achieve at least ${formatScore(e.masteryScore)} to qualify for certification.` : '.')
                    ]);
                } else if (e.masteryScore !== null) {
                    notes.push(['secondary', 'bi-trophy', `Mastery score required: ${formatScore(e.masteryScore)}.`]);
                }
                if (e.sectionWise) {
                    notes.push(['primary', 'bi-layout-split', 'Section-wise exam: Questions are organized into separate sections by topic.']);
                }
                if (e.paid) notes.push(['warning', 'bi-currency-rupee', 'This is a paid test. You may need to complete enrolment or payment before you can start.']);
                if (e.restricted) notes.push(['info', 'bi-lock', 'Access to this test is restricted. It may only be available to eligible users.']);
                $('#xpNotes').innerHTML = notes.map(n => `<div class="alert alert-${n[0]} py-2 small"><i class="bi ${n[1]} me-2"></i>${esc(n[2])}</div>`).join('');

                $('#xpCatsTitle').innerHTML = e.sectionWise ?
                    '<i class="bi bi-diagram-3 me-2"></i>Exam sections' :
                    '<i class="bi bi-diagram-3 me-2"></i>What the test covers';

                const total = e.cats.reduce((s, c) => s + (parseInt(c.count, 10) || 0), 0);
                $('#xpCatsWrap').hidden = e.cats.length === 0;
                $('#xpCats').innerHTML = e.cats.map(c => {
                    const n = parseInt(c.count, 10) || 0;
                    const pct = total ? Math.round(n * 100 / total) : 0;
                    return `<div class="mb-2"><div class="d-flex justify-content-between small"><span>${esc(c.name)}</span><span class="text-muted">${n} question${n === 1 ? '' : 's'}</span></div><div class="xp-bar"><span style="width:${pct}%"></span></div></div>`;
                }).join('');

                $('#xpAfter').innerHTML = (e.showAnswer ?
                        '<li>The correct answers are shown after you finish the test, so you can review your mistakes.</li>' :
                        '<li>The correct answers are not shown after this test.</li>') +
                    (e.isCertification ?
                        `<li>This is a certification course${e.masteryScore !== null ? ` (minimum mastery score: ${esc(formatScore(e.masteryScore))})` : ''}.</li>` :
                        (e.masteryScore !== null ? `<li>Required mastery score: ${esc(formatScore(e.masteryScore))}.</li>` : '')) +
                    '<li>You can come back and attempt other tests at any time.</li>';

                $('#xpAgree').checked = false;
                $('#xpStart').disabled = true;
                $('#xpLoginHint').hidden = LOGGED_IN;
                $('#xpShareText').textContent = 'Share';

                if (updateHash !== false) history.replaceState(null, '', location.pathname + location.search + '#exam-' + e.id);
                modal.show();
            }

            container.addEventListener('click', function(ev) {
                const b = ev.target.closest('.xp-open');
                if (b) openExam(b.dataset.examId);
            });

            $('#xpAgree').addEventListener('change', function() {
                $('#xpStart').disabled = !this.checked;
            });
            $('#xpStart').addEventListener('click', function() {
                if (current && $('#xpAgree').checked) window.location.href = 'exam.php?exam_id=' + encodeURIComponent(current.id);
            });

            modalEl.addEventListener('hidden.bs.modal', function() {
                if (location.hash.startsWith('#exam-')) history.replaceState(null, '', location.pathname + location.search);
            });

            $('#xpShare').addEventListener('click', function() {
                if (!current) return;
                const url = location.origin + location.pathname + '#exam-' + current.id;
                const title = current.name;
                if (navigator.share) {
                    navigator.share({
                        title: title,
                        url: url
                    }).catch(() => {});
                } else if (navigator.clipboard) {
                    navigator.clipboard.writeText(url).then(() => {
                        $('#xpShareText').textContent = 'Link copied';
                    });
                } else {
                    window.prompt('Copy this link', url);
                }
            });

            $('#xpLoginLink').addEventListener('click', function(ev) {
                ev.preventDefault();
                modalEl.addEventListener('hidden.bs.modal', function once() {
                    modalEl.removeEventListener('hidden.bs.modal', once);
                    const lm = document.getElementById('loginModal');
                    if (lm) bootstrap.Modal.getOrCreateInstance(lm).show();
                });
                modal.hide();
            });

            // ---------- start ----------
            readUrl();
            syncInputs();
            apply(true);

            // open a test straight from a shared link (#exam-123)
            if (location.hash.startsWith('#exam-')) {
                const id = location.hash.replace('#exam-', '');
                if (EXAMS[id]) {
                    // make sure the test is not hidden by a filter
                    openExam(id, false);
                }
            }
        })();
    </script>

    <!-- Login Modal -->
    <div class="modal fade" id="loginModal" tabindex="-1" aria-labelledby="loginModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <!-- Modal Header -->
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="loginModalLabel">Login to Your Account</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <!-- Modal Body -->
                <div class="modal-body p-4">
                    <!-- Error Message -->
                    <?php if ($login_failed_dialog) { ?>
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <?php echo $login_failed_dialog; ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php } ?>

                    <!-- Login Form -->
                    <form method="POST" action="">
                        <!-- Email Input -->
                        <div class="mb-3">
                            <label for="eid" class="form-label">Username</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-person"></i></span>
                                <input type="text" class="form-control" id="eid" name="eid" placeholder="Enter your username" required>
                            </div>
                        </div>

                        <!-- Password Input -->
                        <div class="mb-3">
                            <label for="pass" class="form-label">Password</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-lock"></i></span>
                                <input type="password" class="form-control" id="pass" name="pass" placeholder="Enter your password" required>
                            </div>
                        </div>

                        <!-- Show Password Checkbox -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="show-password">
                            <label class="form-check-label" for="show-password">Show Password</label>
                        </div>

                        <!-- Submit Button -->
                        <button type="submit" class="btn btn-primary w-100 mb-3" name="login">
                            Login <i class="bi bi-arrow-right ms-2"></i>
                        </button>

                        <!-- Forgot Password Link -->
                        <div class="text-center">
                            <a href="#" class="text-decoration-none" data-bs-toggle="modal" data-bs-target="#forgotPasswordModal">Forgot Password?</a>
                        </div>
                    </form>
                </div>

                <!-- Modal Footer (Optional) -->
                <div class="modal-footer bg-light">
                    <p class="text-muted small mb-0">Don't have an account? <a href="register_user.php" class="text-primary text-decoration-none">Sign up</a></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Forgot Password Modal -->
    <div class="modal fade" id="forgotPasswordModal" tabindex="-1" aria-labelledby="forgotPasswordModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <!-- Modal Header -->
                <div class="modal-header">
                    <h5 class="modal-title" id="popupLabel">Forgot password?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <!-- Modal Body -->
                <div class="modal-body">
                    <!-- Form with ID and correct action -->
                    <form id="forgot-password-form" action="#" method="POST" onsubmit="showSpinner()">
                        <!-- Email Input -->
                        <div class="mb-3">
                            <label for="reset_username" class="form-label">Email Address</label>
                            <input type="email" class="form-control" id="reset_username" name="reset_username" placeholder="Enter your email address" required>
                            <div class="form-text help-text">
                                Please enter the email address associated with your account. We will send you a link to reset your password.
                            </div>
                        </div>

                        <!-- Hidden Form Identifier -->
                        <input type="hidden" name="form_identifier" value="forgot_password_form">
                    </form>
                </div>

                <!-- Modal Footer -->
                <div class="modal-footer">
                    <!-- Close Button -->
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <!-- Send Email Button with Spinner -->
                    <button type="submit" class="btn btn-primary" id="send-email-button" form="forgot-password-form">
                        <span id="button-text">Send Email</span>
                        <span id="spinner" class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="display: none;"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Error Modal -->
    <?php if ($login_failed_dialog) { ?>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                var myModal = new bootstrap.Modal(document.getElementById('loginModal'));
                myModal.show();
            });
        </script>
    <?php } ?>

    <script>
        // Show/Hide Password
        const passwordInput = document.getElementById('pass');
        const showPasswordCheckbox = document.getElementById('show-password');
        showPasswordCheckbox.addEventListener('change', function() {
            passwordInput.type = this.checked ? 'text' : 'password';
        });
    </script>
    <script>
        function showSpinner() {
            // Disable the submit button to prevent multiple submissions
            const submitButton = document.getElementById('send-email-button');
            submitButton.disabled = true;

            // Show the spinner
            const spinner = document.getElementById('spinner');
            spinner.style.display = 'inline-block';

            // Change the button text (optional)
            const buttonText = document.getElementById('button-text');
            buttonText.textContent = 'Sending...';
        }
    </script>
</body>

</html>