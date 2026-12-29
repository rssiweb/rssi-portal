<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/report_card.php";
require_once __DIR__ . "/holistic_util.php";
require_once __DIR__ . "/../../util/hpc_verify.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Holistic Progress Card (HPC) for a whole academic year: one A4 sheet printed on both sides.
 *   Side 1 (outside, folded in half): right half = front cover (student details), left half = back cover
 *                                     (teacher's observations from the holistic cards of each term)
 *   Side 2 (inside, opened flat in landscape): Part A marks of all three exams, Part B holistic ratings, remarks,
 *                                     grading scale and signatures.
 * Print double-sided, "flip on short edge".
 * Marks, absent rules, grades, ranks and attendance follow print-result.php (see util/report_card.php);
 * holistic data comes from submitted holistic cards only (as print-holistic.php).
 * Class teacher comes from the Class Teachers page (class_teachers.php), else from the latest holistic card.
 */
$e = 'rc_e';
$studentId = trim((string) ($_GET['student_id'] ?? ''));
$academicYear = trim((string) ($_GET['academic_year'] ?? ''));
$showRank = (($_GET['show_rank'] ?? 'yes') === 'no') ? 'no' : 'yes';
$isSearch = $studentId !== '' || $academicYear !== '';

$curStart = (int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1;
$years = [];
for ($i = 0; $i < 5; $i++) $years[] = ($curStart - $i) . '-' . ($curStart - $i + 1);

$error = null;
$student = null;
$card = null;
$hol = ['cards' => [], 'teacher' => ''];
$branchName = '';
if ($isSearch) {
    if ($studentId === '' || !preg_match('/^(\d{4})-(\d{4})$/', $academicYear, $m) || (int) $m[2] !== (int) $m[1] + 1) {
        $error = ['warning', 'Enter a Student ID and choose an academic year.'];
    } else {
        $r = pg_query_params($con, "SELECT * FROM rssimyprofile_student WHERE student_id = $1", [$studentId]);
        $student = $r ? pg_fetch_assoc($r) : null;
        if (!$student) {
            $error = ['danger', 'No student found with the ID ' . $studentId . '.'];
        } else {
            if (!empty($student['preferredbranch'])) {
                $b = pg_query_params($con, "SELECT name FROM office_locations WHERE id = $1", [$student['preferredbranch']]);
                if ($b && pg_num_rows($b)) $branchName = pg_fetch_result($b, 0, 0);
            }
            $card = rc_build($con, $student, $academicYear, $showRank === 'yes');
            $hol = rc_holistic($con, $studentId, $academicYear);
            // class teacher: from the Class Teachers page for this centre, class and group over the session
            // (latest start date wins); if none is set there, the teacher of the latest holistic card
            $sy = (int) substr($academicYear, 0, 4);
            $ct = rc_class_teacher($con, $student['preferredbranch'] ?? '', (string) ($card['class'] ?: ($student['class'] ?? '')),
                (string) ($card['category'] ?: ($student['category'] ?? '')), $sy . '-04-01', ($sy + 1) . '-03-31');
            if ($ct['name'] !== '') $hol['teacher'] = $ct['name'];
            // promoted to: next session's class from the class history; blank if the Annual result is Fail or no record
            $promotedTo = ($card['terms']['Annual']['result'] ?? '') === 'Fail' ? ''
                : rc_promoted_class($con, $studentId, $academicYear, (string) ($card['class'] ?: ($student['class'] ?? '')));
            // new session starts on: next session's start from Academic sessions, else the first class day from 1 April
            // at the student's centre (no holiday or week-off)
            $newSessionStart = rc_date(rc_session_start($con, ($sy + 1) . '-' . ($sy + 2), $student['preferredbranch'] ?? null, (string) ($card['category'] ?: ($student['category'] ?? ''))));
            if (!$card['subjects'] && !$hol['cards']) {
                $error = ['warning', 'No exam marks or submitted holistic cards found for ' . $student['studentname'] . ' (' . $studentId . ') in ' . $academicYear . '.'];
                $card = null;
            }
        }
    }
}

$school = ($student['category'] ?? '') === 'LG1' ? 'KALPANA BUDS SCHOOL' : 'RSSI NGO';
$session = $academicYear !== '' ? substr($academicYear, 0, 4) . '–' . substr($academicYear, -2) : '';
$num = fn($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
$pct = fn($p) => number_format((float) $p, 2) . '%';
$title = $card ? $studentId . '_HPC_' . $academicYear : 'Holistic Progress Card';
// QR opens the public verification page (verify.php) with the student's Scode (made now if the student has none)
$qr = $card ? hpcv_url(hpcv_scode($con, (string) $student['student_id']), $academicYear) : '';
$termAbbr = ['First Term' => 'FT', 'Half Yearly' => 'HY', 'Annual' => 'AN'];
// Short names for the holistic areas so four tables fit across the page
$shortItem = [
    'health_hygiene' => 'Health and hygiene', 'gross_motor' => 'Gross motor skills', 'fine_motor' => 'Fine motor skills', 'fitness' => 'Fitness, physical activity',
    'discipline' => 'Discipline, rules', 'cooperation' => 'Cooperation, teamwork', 'empathy' => 'Empathy, kindness', 'confidence' => 'Self-confidence', 'emotions' => 'Managing emotions',
    'curiosity' => 'Curiosity, questions', 'attention' => 'Attention, focus', 'problem' => 'Problem solving', 'creativity' => 'Creativity', 'communication' => 'Language, communication',
    'art_craft' => 'Art and craft', 'performing' => 'Music, dance, drama', 'sports' => 'Sports and games', 'honesty' => 'Honesty, responsibility', 'respect' => 'Respect, environment',
];
$shortSec = ['physical' => 'Physical development', 'socio' => 'Socio-emotional', 'cognitive' => 'Cognitive, learning', 'arts' => 'Arts, sports, values'];
$dots = fn(int $v) => $v >= 1 && $v <= 4 ? str_repeat('●', $v) . str_repeat('○', 4 - $v) : '';
$measure = function ($v, $unit) use ($num) {
    return $v !== null && $v !== '' ? $num($v) . ' ' . $unit : '–';
};
$guardianLabel = !empty($student['relationwithstudent']) ? ucfirst(strtolower($student['relationwithstudent'])) . "'s name" : "Guardian's name";
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title) ?></title>
    <link href="../img/favicon.ico" rel="icon">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        @page { size: A4 landscape; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e9ebee; color: #111; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; font-size: 11.5px; }

        /* search bar and help (not printed) */
        .bar { display: flex; justify-content: center; padding: 18px 12px 6px; }
        .bar form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: center; background: #fff; border: 1px solid #e3e7ee; border-radius: 12px; padding: 12px 14px; box-shadow: 0 2px 10px rgba(30, 50, 90, .05); }
        .bar input:focus, .bar select:focus { outline: none; border-color: #9fb8ec; box-shadow: 0 0 0 3px rgba(53, 103, 214, .15); }
        .bar input, .bar select { height: 38px; border: 1px solid #cfd6e0; border-radius: 8px; padding: 0 10px; font: inherit; font-size: 14px; background: #fff; }
        .bar input { width: 170px; }
        .bar button, .bar a { height: 38px; border-radius: 8px; border: 1px solid transparent; padding: 0 16px; font: inherit; font-size: 14px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
        .b-go { background: #3567d6; color: #fff; }
        .b-go:hover { background: #2b57b8; }
        .b-print { background: #fff; color: #3567d6; border-color: #c5d5f5 !important; }
        .b-print:not([disabled]):hover { background: #eef3fd; }
        .b-print[disabled] { opacity: .45; cursor: default; }
        .b-link { color: #3567d6; background: transparent; }
        .b-link:hover { text-decoration: underline; }
        .msg { max-width: 760px; margin: 18px auto; padding: 12px 16px; border-radius: 10px; font-size: 14px; }
        .msg.warning { background: #fff7e6; border: 1px solid #f3d3a5; color: #7a4f0c; }
        .msg.danger { background: #fdeeee; border: 1px solid #f1c4c4; color: #8f2424; }
        .msg.info { background: #fff; border: 1px solid #d8dde5; color: #333; }
        .welcome { text-align: center; margin-top: 70px; color: #4b5563; }
        .welcome h1 { font-size: 26px; font-weight: 600; color: #1f2937; margin: 0 0 8px; }
        .welcome p { font-size: 15px; margin: 0; }
        .side-l { width: 297mm; margin: 14px auto 0; font-size: 12px; color: #555; font-weight: 600; letter-spacing: .5px; }

        .sheet { width: 297mm; height: 210mm; margin: 6px auto 10px; background: #fff; overflow: hidden; box-shadow: 0 4px 22px rgba(20, 40, 80, .12); }
        @media print {
            body { background: #fff; }
            .noprint { display: none !important; }
            .sheet { margin: 0; box-shadow: none; page-break-after: always; break-after: page; }
            .sheet:last-child { page-break-after: auto; break-after: auto; }
        }
        @media screen and (max-width: 1150px) { .sheet, .side-l { zoom: .75; } }
        /* Side 2 printed upside down, so both sides come out the right way up on our two-sided printer (switch next to Print) */
        @media print { body.flip-inside .sheet.inner { transform: rotate(180deg); transform-origin: center center; } }
        .flip { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: #374151; cursor: pointer; user-select: none; }
        .flip input { width: 16px; height: 16px; margin: 0; }

        /* ---------- side 1: two A5 halves ---------- */
        .outer { display: grid; grid-template-columns: 1fr 1fr; }
        .half { padding: 9mm 10mm; display: flex; flex-direction: column; position: relative; }
        .half + .half { border-left: 1px dashed #bbb; }
        .fold { position: absolute; top: 3mm; left: -12mm; font-size: 8px; color: #aaa; letter-spacing: 1px; }
        .frame { flex: 1; border: 1.5px solid #222; outline: 1px solid #222; outline-offset: -4px; padding: 8mm 8mm 6mm; display: flex; flex-direction: column; align-items: center; min-height: 0; }
        .logo { display: block; height: 40px; width: auto; margin: 0 auto; align-self: center; position: relative; left: 3px; } /* logo file has extra space on its right */
        .org { text-align: center; margin-top: 3px; }
        .org .n { font-size: 17px; font-weight: 700; letter-spacing: 1.5px; }
        .org .s { font-size: 9.5px; color: #444; line-height: 1.5; }
        .ttl { text-align: center; margin: 10px 0 2px; }
        .ttl .rule { width: 60mm; border-top: 1px solid #222; margin: 0 auto 5px; }
        .ttl .t { font-size: 19px; font-weight: 700; letter-spacing: 2.5px; line-height: 1.2; }
        .ttl .h { font-size: 12px; letter-spacing: 6px; margin-top: 3px; }
        .ttl .y { font-size: 11.5px; margin-top: 5px; color: #333; }
        .ph { width: 32mm; height: 38mm; border: 1px solid #222; margin: 8px 0 6px; overflow: hidden; display: flex; align-items: center; justify-content: center; color: #888; font-size: 9px; text-align: center; }
        .ph img { width: 100%; height: 100%; object-fit: cover; }
        .fields { width: 100%; display: grid; grid-template-columns: 1fr 1fr; gap: 6px 8mm; margin-top: 4px; }
        .fd span { display: block; font-size: 8.5px; text-transform: uppercase; letter-spacing: .8px; color: #555; }
        .fd b { display: block; font-size: 12px; font-weight: 600; border-bottom: 1px solid #999; padding: 1px 0 2px; min-height: 19px; }
        .fd.w { grid-column: 1 / -1; }
        .cfoot { margin-top: auto; width: 100%; text-align: center; font-size: 9px; color: #444; border-top: 1px solid #222; padding-top: 4px; }
        .bc { width: 100%; }
        .bc h3 { margin: 0 0 6px; font-size: 12.5px; letter-spacing: 1px; text-align: center; }
        .term { border: 1px solid #777; margin-bottom: 6px; }
        .term .th { display: flex; justify-content: space-between; background: #e6e6e6; padding: 2px 6px; font-weight: 700; font-size: 10.5px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .term .th span { font-weight: 400; color: #333; }
        .term .tb { padding: 3px 6px 4px; font-size: 9.6px; line-height: 1.35; }
        .term .tb p { margin: 0 0 2px; }
        .term .tb b { font-weight: 600; }
        .term .tb .none { color: #777; }
        .qr { display: flex; align-items: center; gap: 8px; margin-top: auto; width: 100%; border-top: 1px solid #222; padding-top: 5px; font-size: 9px; color: #444; }
        .qr img { width: 18mm; height: 18mm; flex: none; }

        /* ---------- side 2: inside, landscape ---------- */
        .inner { padding: 8mm 10mm; display: flex; flex-direction: column; }
        .bh { display: flex; align-items: center; gap: 10px; border-bottom: 1.5px solid #222; padding-bottom: 4px; }
        .bh img { height: 30px; }
        .bh .o { flex: 1; font-size: 10.5px; color: #333; }
        .bh .o b { font-size: 13px; color: #111; }
        .bh .r { text-align: right; font-size: 10.5px; }
        .band { background: #e0e0e0; text-align: center; font-weight: 700; font-size: 12.5px; padding: 2px; margin: 4px 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .who { display: grid; grid-template-columns: repeat(4, 1fr); gap: 2px 14px; margin-bottom: 4px; font-size: 11px; }
        .who span { color: #555; margin-right: 4px; }
        table.m { width: 100%; border-collapse: collapse; font-size: 10.6px; }
        table.m th, table.m td { border: 1px solid #555; padding: 2px 3px; text-align: center; }
        table.m thead th { background: #f0f0f0; font-weight: 600; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.m thead tr.t th { background: #e0e0e0; }
        table.m td.s { text-align: left; font-weight: 600; white-space: nowrap; }
        table.m td.b { font-weight: 600; }
        table.m td.na { color: #aaa; }
        table.m td.jl { font-style: italic; font-size: 9.5px; }
        .jl-note { font-size: 9.5px; color: #444; margin: 3px 0 0; }
        table.m td.ab { font-weight: 700; }
        table.m small { color: #666; font-weight: 400; }
        table.m .sep { border-left: 2px solid #111; }
        table.m tfoot td { background: #f7f7f7; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.m tfoot td.l { text-align: left; font-weight: 600; }
        .sub { display: flex; justify-content: space-between; align-items: baseline; margin: 6px 0 3px; gap: 10px; }
        .sub b { font-size: 11.5px; white-space: nowrap; }
        .lv { font-size: 9.5px; color: #333; text-align: right; }
        .lv i { font-style: normal; letter-spacing: 1px; }
        .hgrid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; }
        table.h { width: 100%; border-collapse: collapse; font-size: 9.4px; }
        table.h th, table.h td { border: 1px solid #888; padding: 1px 3px; }
        table.h th { background: #eee; font-weight: 600; text-align: center; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.h th.a { text-align: left; }
        table.h td.d { text-align: center; letter-spacing: 1px; white-space: nowrap; font-size: 9px; width: 13%; }
        .hnone { border: 1px dashed #aaa; padding: 6px 8px; color: #666; font-size: 10px; }
        .low { display: grid; grid-template-columns: 1.3fr 1fr; gap: 10px; margin-top: 6px; align-items: start; }
        .box { border: 1px solid #555; padding: 4px 7px; }
        .box h4 { margin: 0 0 2px; font-size: 10.5px; }
        .line { border-bottom: 1px solid #888; height: 15px; }
        .line-v { border-bottom: 1px solid #888; min-height: 15px; font-size: 11px; font-weight: 600; padding-top: 2px; }
        .end-rem { margin: 3px 0 4px; font-size: 10.5px; line-height: 1.45; border-bottom: 1px solid #888; padding-bottom: 4px; }
        .sc { width: 100%; border-collapse: collapse; font-size: 9.6px; }
        .sc td, .sc th { border: 1px solid #aaa; padding: 0 4px; text-align: center; }
        .sc th { background: #f0f0f0; }
        .sign { display: grid; grid-template-columns: repeat(4, 1fr); gap: 24px; margin-top: auto; padding-top: 16px; font-size: 10.5px; text-align: center; }
        .sign div { border-top: 1px solid #222; padding-top: 2px; }
        .foot { margin-top: 3px; font-size: 9px; color: #666; display: flex; justify-content: space-between; }
    </style>
</head>

<body>
    <div class="bar noprint">
        <form method="get" action="">
            <input name="student_id" placeholder="Student ID" value="<?= $e($studentId) ?>" required aria-label="Student ID">
            <select name="academic_year" required aria-label="Academic year">
                <option value="" disabled <?= $academicYear === '' ? 'selected' : '' ?> hidden>Select Year</option>
                <?php foreach ($years as $y): ?><option value="<?= $y ?>" <?= $y === $academicYear ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                <?php if ($academicYear !== '' && !in_array($academicYear, $years, true)): ?><option selected><?= $e($academicYear) ?></option><?php endif; ?>
            </select>
            <select name="show_rank" aria-label="Print rank">
                <option value="yes" <?= $showRank === 'yes' ? 'selected' : '' ?>>Print Rank: Yes</option>
                <option value="no" <?= $showRank === 'no' ? 'selected' : '' ?>>Print Rank: No</option>
            </select>
            <button type="submit" class="b-go"><i class="bi bi-search"></i> Search</button>
            <button type="button" class="b-print" onclick="window.print()" <?= $card ? '' : 'disabled' ?>><i class="bi bi-printer"></i> Print</button>
            <label class="flip" title="For printing on both sides: the inside page is turned upside down so it comes out the right way up"><input type="checkbox" id="flipInside" checked> Inside upside down</label>
            <a class="b-link" href="print-result.php<?= $studentId !== '' ? '?student_id=' . urlencode($studentId) : '' ?>">Single exam card</a>
        </form>
    </div>

    <?php if ($error): ?>
        <div class="msg <?= $error[0] ?> noprint"><?= $e($error[1]) ?></div>
    <?php elseif (!$card): ?>
        <div class="welcome noprint">
            <h1>Holistic Progress Card (HPC)</h1>
            <p>All three exams and the holistic cards of one academic year on a single folded sheet. Enter a Student ID and choose the year.</p>
        </div>
    <?php else:
        $o = $card['overall'];
        $hc = $hol['cards'];
        $tpl = hc_template(); ?>
        <div class="msg info noprint"><i class="bi bi-info-circle"></i> Print on both sides of one A4 sheet and choose <b>flip on short edge</b>. Fold side 1 in half: the right half is the front cover. The inside opens flat in landscape.</div>

        <!-- ===== SIDE 1: outside (back cover | front cover) ===== -->
        <div class="side-l noprint">Side 1 · outside (fold in the middle)</div>
        <div class="sheet outer">
            <div class="half">
                <div class="frame" style="align-items:stretch">
                    <div class="bc">
                        <h3>TEACHER'S OBSERVATIONS</h3>
                        <?php foreach (RC_TERMS as $t): $c = $hc[$t] ?? null; ?>
                            <div class="term">
                                <div class="th"><?= $e($t) ?> <span>Height <?= $e($measure($c['height_cm'] ?? null, 'cm')) ?> · Weight <?= $e($measure($c['weight_kg'] ?? null, 'kg')) ?></span></div>
                                <div class="tb">
                                    <?php if (!$c): ?>
                                        <p class="none">Not prepared yet.</p>
                                    <?php else:
                                        foreach (['overall_remarks' => 'Remarks', 'strengths' => 'Strengths', 'areas_to_improve' => 'To improve', 'parent_suggestions' => 'For parents'] as $k => $lbl):
                                            if (trim((string) ($c[$k] ?? '')) === '') continue;
                                            if ($t === 'Annual' && $k === 'overall_remarks') continue; // printed inside as the end-of-year remarks ?>
                                            <p><b><?= $lbl ?>:</b> <?= $e($c[$k]) ?></p>
                                    <?php endforeach;
                                    endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="qr">
                        <img src="https://api.qrserver.com/v1/create-qr-code/?size=140x140&data=<?= urlencode($qr) ?>" alt="QR code">
                        <div>Scan the QR code to check this card.<br>Email: info@rssi.in · Website: www.rssi.in<br><?= $e($school) ?> · <?= $e($studentId) ?> · <?= $e($academicYear) ?></div>
                    </div>
                </div>
            </div>
            <div class="half">
                <span class="fold noprint">FOLD</span>
                <div class="frame">
                    <img class="logo" src="../img/logo_bg.png" alt="Logo">
                    <div class="org">
                        <div class="n"><?= $e($school) ?></div>
                        <div class="s">(A division of Rina Shiksha Sahayak Foundation)<br>NGO-DARPAN Id: WB/2021/0282726 · CIN: U80101WB2020NPL237900</div>
                    </div>
                    <div class="ttl">
                        <div class="rule"></div>
                        <div class="t">HOLISTIC PROGRESS<br>CARD</div>
                        <div class="h">( H P C )</div>
                        <div class="y">Academic Session <?= $e($session) ?></div>
                    </div>
                    <div class="ph"><?php if (!empty($student['photourl'])): ?><img src="<?= $e($student['photourl']) ?>" alt="Photo" onerror="this.replaceWith('Photograph of student')"><?php else: ?>Photograph of student<?php endif; ?></div>
                    <div class="fields">
                        <div class="fd w"><span>Name of the student</span><b><?= $e($student['studentname']) ?></b></div>
                        <div class="fd"><span>Student ID</span><b><?= $e($student['student_id']) ?></b></div>
                        <div class="fd"><span>Date of birth</span><b><?= $e(rc_date($student['dateofbirth'] ?? '')) ?></b></div>
                        <div class="fd"><span>Class / Learning group</span><b><?= $e(trim(($card['class'] ?: $student['class']) . ' / ' . ($card['category'] ?: $student['category']), ' /')) ?></b></div>
                        <div class="fd"><span>Branch</span><b><?= $e(trim(($student['preferredbranch'] ?? '') . ($branchName !== '' ? ' - ' . $branchName : ''), ' -')) ?></b></div>
                        <div class="fd w"><span><?= $e($guardianLabel) ?></span><b><?= $e($student['guardiansname'] ?? '') ?></b></div>
                        <div class="fd"><span>Contact number</span><b><?= $e($student['contact'] ?? '') ?></b></div>
                        <div class="fd"><span>Date of admission</span><b><?= $e(rc_date($student['doa'] ?? '')) ?></b></div>
                        <div class="fd w"><span>Class teacher</span><b><?= $e($hol['teacher']) ?></b></div>
                    </div>
                    <div class="cfoot">www.rssi.in</div>
                </div>
            </div>
        </div>

        <!-- ===== SIDE 2: inside (landscape) ===== -->
        <div class="side-l noprint">Side 2 · inside<span id="flipNote"> · prints upside down</span></div>
        <div class="sheet inner">
            <div class="bh">
                <img src="../img/logo_bg.png" alt="Logo">
                <div class="o"><b><?= $e($school) ?></b> · (A division of Rina Shiksha Sahayak Foundation)</div>
                <div class="r"><b>Academic Session <?= $e($session) ?></b><br>Printed on <?= date('d/m/Y') ?></div>
            </div>
            <div class="band">Holistic Progress Card (HPC)</div>
            <div class="who">
                <div><span>Name:</span><b><?= $e($student['studentname']) ?></b></div>
                <div><span>Student ID:</span><b><?= $e($student['student_id']) ?></b></div>
                <div><span>Class / Group:</span><b><?= $e(trim(($card['class'] ?: $student['class']) . ' / ' . ($card['category'] ?: $student['category']), ' /')) ?></b></div>
                <div><span>Branch:</span><b><?= $e(trim(($student['preferredbranch'] ?? '') . ($branchName !== '' ? ' - ' . $branchName : ''), ' -')) ?></b></div>
            </div>

            <div class="sub"><b>Part A · Scholastic record</b><span class="lv">Marks are obtained / full marks · A = absent (counted as 0) · – = no paper</span></div>
            <?php if (!$card['subjects']): ?>
                <div class="hnone">No exam marks have been entered for this academic year yet.</div>
            <?php else: ?>
                <table class="m">
                    <thead>
                        <tr class="t">
                            <th rowspan="2" style="width:12%">Subject</th>
                            <?php foreach (RC_TERMS as $t): ?><th colspan="4" class="sep"><?= $e($t) ?> Exam</th><?php endforeach; ?>
                            <th colspan="2" class="sep">Whole Year</th>
                        </tr>
                        <tr>
                            <?php foreach (RC_TERMS as $t): ?><th class="sep">Written</th><th>Viva</th><th>Total</th><th>Grade</th><?php endforeach; ?>
                            <th class="sep">Total</th><th>Grade</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($card['subjects'] as $subject => $cells): ?>
                            <tr>
                                <td class="s"><?= $e($subject) ?></td>
                                <?php foreach (RC_TERMS as $t):
                                    $c = $cells[$t] ?? null;
                                    if (!empty($card['joined_later'][$t])): ?>
                                        <td class="sep na">–</td><td class="na">–</td><td class="na">–</td><td class="na">–</td>
                                    <?php elseif (!$c): ?>
                                        <td class="sep na">–</td><td class="na">–</td><td class="na">–</td><td class="na">–</td>
                                    <?php else:
                                        $cell = function ($v, $full, $cls = '') use ($e) {
                                            $cls = trim($cls);
                                            if ($v === null) return '<td class="' . trim($cls . ' na') . '">–</td>';
                                            if ($v === 'A') return '<td class="' . trim($cls . ' ab') . '">A</td>';
                                            return '<td' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $e($v) . ' <small>/' . $e($full + 0) . '</small></td>';
                                        }; ?>
                                        <?= $cell($c['w'], $c['fw'], 'sep') ?>
                                        <?= $cell($c['v'], $c['fv']) ?>
                                        <td class="b"><?= $e($c['got'] + 0) ?> <small>/<?= $e($c['full'] + 0) ?></small></td>
                                        <td class="b"><?= $e($c['grade']) ?></td>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <td class="sep b"><?= $e($cells['_year']['got'] + 0) ?> <small>/<?= $e($cells['_year']['full'] + 0) ?></small></td>
                                <td class="b"><?= $e($cells['_year']['grade']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td class="l">Total</td>
                            <?php foreach (RC_TERMS as $t): $x = $card['terms'][$t] ?? null; ?>
                                <?php if (!empty($card['joined_later'][$t])): ?>
                                    <td colspan="3" class="sep na">–</td><td class="na">–</td>
                                <?php else: ?>
                                    <td colspan="3" class="sep"><b><?= $x ? $e($num($x['got'])) . ' / ' . $e($num($x['full'])) . ' (' . $e($pct($x['pct'])) . ')' : '–' ?></b></td>
                                    <td><b><?= $e($x['grade'] ?? '') ?></b></td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <td class="sep"><b><?= $o['full'] > 0 ? $e($num($o['got'])) . ' / ' . $e($num($o['full'])) : '–' ?></b> <small><?= $o['full'] > 0 ? $e($pct($o['pct'])) : '' ?></small></td>
                            <td><b><?= $e($o['grade']) ?></b></td>
                        </tr>
                        <tr>
                            <td class="l"><?= $showRank === 'yes' ? 'Result · Rank' : 'Result' ?></td>
                            <?php foreach (RC_TERMS as $t): $x = $card['terms'][$t] ?? null; ?>
                                <td colspan="4" class="sep"><?php $ts = $card['term_state'][$t] ?? ($x ? 'ok' : 'not_held'); if ($ts === 'joined_later'): ?>Joined after this exam<?php elseif ($ts === 'not_created'): ?>Not assessed<?php elseif (!$x): ?>Not held yet<?php else: ?><b><?= $e(strtoupper($x['result'] ?: '–')) ?></b><?= $x['grade_desc'] ? ' <small>' . $e($x['grade_desc']) . '</small>' : '' ?><?= $showRank === 'yes' ? ' · ' . ($x['rank'] ? '<b>' . $e($x['rank']) . '</b>' : '***') : '' ?><?php endif; ?></td>
                            <?php endforeach; ?>
                            <td colspan="2" class="sep"><b><?= $e(strtoupper($o['result'] ?: '–')) ?></b></td>
                        </tr>
                        <tr>
                            <td class="l">Attendance</td>
                            <?php foreach (RC_TERMS as $t): $x = $card['terms'][$t] ?? null; ?>
                                <td colspan="4" class="sep"><?= !empty($card['joined_later'][$t]) ? '–' : ($x && $x['att'] !== null ? '<b>' . $e(number_format($x['att'], 2)) . '%</b> <small>(' . $e(rc_date($x['att_from'])) . ' – ' . $e(rc_date($x['att_to'])) . ')</small>' : '–') ?></td>
                            <?php endforeach; ?>
                            <td colspan="2" class="sep"><?= $showRank === 'yes' ? '<small>Rank shown for 1st–3rd with 75%+</small>' : '' ?></td>
                        </tr>
                    </tfoot>
                </table>
                <?php if (array_filter($card['joined_later'] ?? [])):
                    $cnt = $o['terms_counted'] ?? []; ?>
                    <p class="jl-note">Admitted on <?= $e(rc_date($card['doa'])) ?>: the whole year is based on <?= $cnt ? $e(implode(' and ', array_map(fn($t) => $t . ' Exam', $cnt))) : 'the exams after admission' ?> only. Exams held before admission are not counted.</p>
                <?php endif; ?>
            <?php endif; ?>

            <div class="sub"><b>Part B · Holistic development</b>
                <span class="lv">FT = First Term · HY = Half Yearly · AN = Annual &nbsp;&nbsp; <?php foreach (hc_levels() as $n => $lbl): ?><i><?= $dots($n) ?></i> <?= $e($lbl) ?> &nbsp; <?php endforeach; ?></span></div>
            <?php if (!$hc): ?>
                <div class="hnone">No holistic progress card has been submitted for this academic year yet.</div>
            <?php else: ?>
                <div class="hgrid">
                    <?php foreach ($tpl as $sk => $sec): ?>
                        <table class="h">
                            <tr><th class="a"><?= $e($shortSec[$sk] ?? $sec['title']) ?></th><?php foreach (RC_TERMS as $t): ?><th><?= $termAbbr[$t] ?></th><?php endforeach; ?></tr>
                            <?php foreach ($sec['items'] as $ik => $label): ?>
                                <tr>
                                    <td><?= $e($shortItem[$ik] ?? $label) ?></td>
                                    <?php foreach (RC_TERMS as $t): ?><td class="d"><?= $dots((int) ($hc[$t]['ratings'][$ik] ?? 0)) ?></td><?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php for ($i = count($sec['items']); $i < max(array_map(fn($s) => count($s['items']), $tpl)); $i++): ?><tr><td>&nbsp;</td><td></td><td></td><td></td></tr><?php endfor; ?>
                        </table>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="low">
                <div class="box">
                    <h4>Class teacher's remarks (end of year)</h4>
                    <?php $endRemarks = trim((string) ($hc['Annual']['overall_remarks'] ?? '')); ?>
                    <?php if ($endRemarks !== ''): ?>
                        <p class="end-rem"><?= nl2br($e($endRemarks)) ?></p>
                    <?php else: ?>
                        <div class="line"></div><div class="line"></div>
                    <?php endif; ?>
                    <div style="display:flex;gap:16px;margin-top:5px">
                        <div style="flex:1"><h4>Promoted to class</h4><?php if (($promotedTo ?? '') !== ''): ?><div class="line-v"><?= $e($promotedTo) ?></div><?php else: ?><div class="line"></div><?php endif; ?></div>
                        <div style="flex:1"><h4>New session starts on</h4><?php if (($newSessionStart ?? '') !== ''): ?><div class="line-v"><?= $e($newSessionStart) ?></div><?php else: ?><div class="line"></div><?php endif; ?></div>
                    </div>
                </div>
                <div class="box">
                    <h4>Grading scale</h4>
                    <?php if ($o['ranges']): ?>
                        <table class="sc">
                            <tr><th>Marks</th><th>Grade</th><th>Meaning</th><th>Marks</th><th>Grade</th><th>Meaning</th></tr>
                            <?php $rg = array_values($o['ranges']);
                            $half = (int) ceil(count($rg) / 2);
                            $label = function ($g) {
                                $max = floor($g['max_percentage']);
                                return strtolower($g['description']) === 'fail' ? 'Below ' . ($max + 1) . '%' : round($g['min_percentage']) . '–' . $max . '%';
                            };
                            for ($i = 0; $i < $half; $i++): $a = $rg[$i]; $b = $rg[$i + $half] ?? null; ?>
                                <tr>
                                    <td><?= $e($label($a)) ?></td><td><b><?= $e($a['grade']) ?></b></td><td><?= $e($a['description']) ?></td>
                                    <?php if ($b): ?><td><?= $e($label($b)) ?></td><td><b><?= $e($b['grade']) ?></b></td><td><?= $e($b['description']) ?></td><?php else: ?><td></td><td></td><td></td><?php endif; ?>
                                </tr>
                            <?php endfor; ?>
                        </table>
                    <?php else: ?>
                        <div style="color:#666">No grading rule applies to these exams.</div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="sign"><div>Class Teacher</div><div>Centre In-charge</div><div>Parent / Guardian</div><div>Date</div></div>
            <div class="foot">
                <span>This is a computer-generated card. Scan the QR code on the back cover to check it.</span>
                <span><?= $e($school) ?> · <?= $e($studentId) ?> · <?= $e($academicYear) ?></span>
            </div>
        </div>
    <?php endif; ?>
    <script>
        // Inside page upside down when printing: on by default, the choice is remembered on this computer
        (function() {
            var box = document.getElementById('flipInside'), note = document.getElementById('flipNote');
            if (!box) return;
            try { if (localStorage.getItem('rssi-result-flip-inside') === '0') box.checked = false; } catch (e) {}
            var apply = function() {
                document.body.classList.toggle('flip-inside', box.checked);
                if (note) note.style.display = box.checked ? '' : 'none';
                try { localStorage.setItem('rssi-result-flip-inside', box.checked ? '1' : '0'); } catch (e) {}
            };
            box.addEventListener('change', apply);
            apply();
        })();
    </script>
</body>

</html>
