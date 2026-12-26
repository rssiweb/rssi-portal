<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../util/report_card.php';

/*
 * Public page opened by the QR code on a Holistic Progress Card. Shows that the card was issued by the school and
 * the few details needed to compare with the printed card: name, ID, class, centre, session and each exam's result.
 * Nothing else (no photo, date of birth, guardian, phone, address or holistic ratings).
 * The student is found by their Scode (random code on the student record); a wrong or made-up code is "not valid".
 */
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$e = 'rc_e';

$scode = trim((string) ($_GET['scode'] ?? ''));
$ay = trim((string) ($_GET['y'] ?? ''));

$state = 'invalid';   // invalid | ok
$student = $card = null;
$centre = $className = '';
$okFormat = preg_match('/^[A-Za-z0-9_-]{6,64}$/', $scode) && preg_match('/^(\d{4})-(\d{4})$/', $ay, $m) && (int) $m[2] === (int) $m[1] + 1;
if ($okFormat) {
    $r = pg_query_params($con, "SELECT student_id, studentname, class, category, preferredbranch, doa FROM rssimyprofile_student
        WHERE scode = $1 AND COALESCE(scode, '') <> '' LIMIT 2", [$scode]);
    $found = $r ? (pg_fetch_all($r) ?: []) : [];
    if (count($found) === 1) {   // a code shared by two students proves nothing
        $student = $found[0];
        $card = rc_build($con, $student, $ay, false);
        $className = rc_class_name($con, (string) ($card['class'] ?: $student['class']));
        if (!empty($student['preferredbranch'])) {
            $b = pg_query_params($con, "SELECT name FROM office_locations WHERE id::text = $1::text", [$student['preferredbranch']]);
            if ($b && pg_num_rows($b)) $centre = (string) pg_fetch_result($b, 0, 0);
        }
        $state = 'ok';
    }
}
$school = ($student['category'] ?? '') === 'LG1' ? 'Kalpana Buds School' : 'RSSI NGO';
$session = $okFormat ? substr($ay, 0, 4) . '–' . substr($ay, -2) : '';
$pct = fn($p) => number_format((float) $p, 2) . '%';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $state === 'ok' ? 'Verified: Holistic Progress Card' : 'Holistic Progress Card check' ?></title>
    <link href="img/favicon.ico" rel="icon">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f4f6f9; color: #1f2937; }
        .wrap { max-width: 520px; margin: 0 auto; padding: 22px 14px 40px; }
        .logo { display: block; height: 44px; margin: 0 auto 14px; }
        .card { background: #fff; border: 1px solid #e3e8ef; border-radius: 14px; overflow: hidden; }
        .st { padding: 20px 18px; text-align: center; border-bottom: 1px solid #e3e8ef; }
        .st .ic { width: 54px; height: 54px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 28px; font-weight: 700; margin-bottom: 8px; }
        .st.ok .ic { background: #e7f6ec; color: #1e7b3c; }
        .st.no .ic { background: #fdeeee; color: #b42318; }
        .st.wait .ic { background: #fff4e5; color: #b54708; }
        .st h1 { font-size: 1.2rem; margin: 0 0 4px; }
        .st p { margin: 0; color: #5f6b7a; font-size: .92rem; line-height: 1.5; }
        dl { margin: 0; padding: 6px 18px; }
        dl div { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid #f0f2f5; font-size: .93rem; }
        dl div:last-child { border-bottom: 0; }
        dt { color: #6b7280; }
        dd { margin: 0; font-weight: 600; text-align: right; }
        h2 { font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: 0; padding: 12px 18px 4px; border-top: 1px solid #e3e8ef; }
        table { width: 100%; border-collapse: collapse; font-size: .9rem; }
        th, td { padding: 8px 18px; text-align: left; border-bottom: 1px solid #f0f2f5; }
        th { font-size: .72rem; color: #6b7280; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
        td.r, th.r { text-align: right; }
        .pass { color: #1e7b3c; font-weight: 600; }
        .fail { color: #b42318; font-weight: 600; }
        .note { padding: 12px 18px 16px; font-size: .82rem; color: #5f6b7a; line-height: 1.5; background: #fafbfc; border-top: 1px solid #e3e8ef; }
        .foot { text-align: center; font-size: .78rem; color: #8a94a3; margin-top: 16px; line-height: 1.6; }
        .foot a { color: #3567d6; text-decoration: none; }
    </style>
</head>

<body>
    <div class="wrap">
        <img class="logo" src="img/logo_bg.png" alt="RSSI">
        <div class="card">
            <?php if ($state === 'ok'): ?>
                <div class="st ok">
                    <div class="ic">✓</div>
                    <h1>Verified</h1>
                    <p>This Holistic Progress Card was issued by <b><?= $e($school) ?></b><?= $school === 'Kalpana Buds School' ? ' (a division of Rina Shiksha Sahayak Foundation)' : ' (Rina Shiksha Sahayak Foundation)' ?>.</p>
                </div>
                <dl>
                    <div><dt>Student</dt><dd><?= $e($student['studentname']) ?></dd></div>
                    <div><dt>Student ID</dt><dd><?= $e($student['student_id']) ?></dd></div>
                    <div><dt>Class</dt><dd><?= $e($className ?: '–') ?></dd></div>
                    <div><dt>Centre</dt><dd><?= $e($centre ?: '–') ?></dd></div>
                    <div><dt>Session</dt><dd><?= $e($session) ?></dd></div>
                </dl>
                <h2>Results</h2>
                <?php if (!$card['terms']): ?>
                    <p class="note" style="border-top:0;background:#fff">No exam results are recorded for this session yet.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>Exam</th><th class="r">Percentage</th><th class="r">Grade</th><th class="r">Result</th></tr></thead>
                        <tbody>
                            <?php foreach (RC_TERMS as $t): if (!isset($card['terms'][$t])) continue; $x = $card['terms'][$t]; ?>
                                <?php if (!empty($x['joined_later'])): ?>
                                    <tr><td><?= $e($t) ?></td><td class="r" colspan="3" style="color:#8a94a3">Joined after this exam · not counted</td></tr>
                                <?php continue; endif; ?>
                                <tr>
                                    <td><?= $e($t) ?></td>
                                    <td class="r"><?= $x['full'] > 0 ? $pct($x['pct']) : '–' ?></td>
                                    <td class="r"><?= $e($x['grade'] ?: '–') ?></td>
                                    <td class="r <?= $x['result'] === 'Pass' ? 'pass' : ($x['result'] === 'Fail' ? 'fail' : '') ?>"><?= $e($x['result'] ?: '–') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <div class="note">Compare these details with the printed card. If anything differs, the card may have been changed: please contact us. Results shown are as recorded today.</div>
            <?php else: ?>
                <div class="st no">
                    <div class="ic">✕</div>
                    <h1>Not valid</h1>
                    <p>We could not verify this card. The QR code may be damaged, or the link may have been changed. Please scan the QR code on the printed card again, or contact us to confirm it.</p>
                </div>
            <?php endif; ?>
        </div>
        <div class="foot">Rina Shiksha Sahayak Foundation · <a href="mailto:info@rssi.in">info@rssi.in</a> · <a href="https://www.rssi.in">www.rssi.in</a></div>
    </div>
</body>

</html>
