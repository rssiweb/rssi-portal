<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/holistic_util.php';

/* Same inputs as print-result.php: student_id, exam_type, academic_year (print=True hides the search bar) */
$student_id    = strtoupper(trim($_GET['student_id'] ?? ''));
$exam_type     = trim($_GET['exam_type'] ?? '');
$academic_year = trim($_GET['academic_year'] ?? '');
$print         = (($_GET['print'] ?? 'False') === 'True');
$is_search     = isset($_GET['student_id'], $_GET['exam_type'], $_GET['academic_year']);

/* Print language: the page is translated in the browser with Google Translate (names, IDs and numbers are kept as they are) */
$languages = ['en' => 'English', 'hi' => 'Hindi (हिन्दी)', 'bn' => 'Bengali (বাংলা)', 'ur' => 'Urdu (اردو)', 'mr' => 'Marathi (मराठी)',
    'gu' => 'Gujarati (ગુજરાતી)', 'pa' => 'Punjabi (ਪੰਜਾਬੀ)', 'or' => 'Odia (ଓଡ଼ିଆ)', 'ta' => 'Tamil (தமிழ்)', 'te' => 'Telugu (తెలుగు)',
    'kn' => 'Kannada (ಕನ್ನಡ)', 'ml' => 'Malayalam (മലയാളം)', 'as' => 'Assamese (অসমীয়া)', 'ne' => 'Nepali (नेपाली)'];
$lang = array_key_exists($_GET['lang'] ?? '', $languages) ? $_GET['lang'] : 'en';

$card = null;
$problem = null;
if ($is_search) {
    if ($student_id === '' || !in_array($exam_type, HC_EXAM_TYPES, true) || !preg_match('/^\d{4}-\d{4}$/', $academic_year)) {
        $problem = ['warning', 'Invalid search', 'Please enter a Student ID and choose a valid exam and academic year.'];
    } else {
        $r = pg_query_params($con, "SELECT id FROM holistic_cards WHERE student_id = $1 AND exam_type = $2 AND academic_year = $3", [$student_id, $exam_type, $academic_year]);
        $cid = $r && pg_num_rows($r) ? (int)pg_fetch_result($r, 0, 0) : 0;
        $card = $cid ? hc_load($con, $cid) : null;
        if (!$card) {
            $problem = ['warning', 'No holistic card', "There is no holistic progress card for $student_id for $exam_type $academic_year."];
        } elseif ($card['status'] !== 'Submitted') {
            $problem = ['info', 'Not submitted yet', 'The class teacher (' . ($card['teacher_name'] ?: $card['teacher_id']) . ') has not submitted this card yet. Current status: '
                . ($card['status'] === 'Assigned' ? 'not started' : 'draft') . '.'];
            $card = null;
        }
    }
}
$levels = hc_levels();
$levelColors = [1 => '#f97316', 2 => '#eab308', 3 => '#22a06b', 4 => '#4154f1'];
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $card ? hc_e('Holistic Card - ' . $card['student_id'] . ' - ' . $exam_type . ' ' . $academic_year) : 'Holistic Progress Card' ?></title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { background: #eef0f4; font-family: Roboto, Arial, sans-serif; color: #1f2937; }
        .sheet { background: #fff; width: 210mm; min-height: 297mm; margin: 16px auto; padding: 12mm 13mm; box-shadow: 0 4px 18px rgba(0,0,0,.08); }
        .org p { margin: 0; font-size: 12.5px; }
        .org .nm { font-size: 16px; font-weight: 700; letter-spacing: .3px; }
        .band { background: #e0e0e0; text-align: center; font-weight: 700; font-size: 15px; letter-spacing: .5px; padding: 4px; margin: 8px 0 10px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .det td { font-size: 12.5px; padding: 3px 6px; border: 0; }
        .det td.k { color: #555; width: 22%; }
        .det td.v { font-weight: 600; width: 28%; }
        .sec-t { font-weight: 700; font-size: 13px; background: #f3f4f8; padding: 4px 8px; margin: 10px 0 0; border: 1px solid #d9dce5; border-bottom: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.rt { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.rt th, table.rt td { border: 1px solid #d9dce5; padding: 3px 6px; }
        table.rt th { background: #fafbfd; font-weight: 600; text-align: center; font-size: 11px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.rt td.m { text-align: center; width: 13%; }
        .dot { display: inline-block; width: 11px; height: 11px; border-radius: 50%; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .sec-note { font-size: 11.5px; border: 1px solid #d9dce5; border-top: 0; padding: 3px 8px; color: #374151; }
        .notes { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 10px; }
        .note { border: 1px solid #d9dce5; border-radius: 4px; padding: 5px 8px; font-size: 12px; min-height: 60px; }
        .note b { display: block; font-size: 11.5px; color: #374151; margin-bottom: 2px; }
        .note div { white-space: pre-line; }
        .sign { display: flex; justify-content: space-between; margin-top: 70px; font-size: 12px; }
        .sign div { text-align: center; width: 30%; border-top: 1px solid #999; padding-top: 4px; }
        .sign small { display: block; color: #555; }
        .sign .date { margin-top: 10px; font-size: 11px; color: #555; text-align: left; }
        /* Google Translate: no toolbar, nothing pushed down, nothing in print */
        .goog-te-banner-frame, .skiptranslate iframe, #goog-gt-tt, .goog-te-balloon-frame, .goog-tooltip { display: none !important; }
        body { top: 0 !important; }
        .goog-text-highlight { background: none !important; box-shadow: none !important; }
        #google_translate_element { display: none; }
        .tr-status { font-size: 12px; color: #6b7280; }
        .foot { font-size: 10.5px; color: #777; margin-top: 12px; display: flex; justify-content: space-between; }
        .legend span { font-size: 11px; margin-right: 10px; }
        .searchbar { max-width: 210mm; margin: 12px auto 0; }
        .note, .sign-wrap, table.rt tr { break-inside: avoid; }
        @media print {
            @page { size: A4; margin: 0; }
            body { background: #fff; line-height: 1.3; }
            .noprint { display: none !important; }
            .sheet { margin: 0; box-shadow: none; width: auto; min-height: auto; padding: 6mm 10mm 5mm; }
            /* compact so a normal card fits on one A4 page; very long notes continue on page 2 */
            .org p { font-size: 11px; } .org .nm { font-size: 14px; }
            .band { margin: 5px 0 6px; padding: 3px; font-size: 13.5px; }
            .det td { padding: 1px 5px; font-size: 11.5px; }
            .sec-t { margin-top: 6px; padding: 2px 7px; font-size: 12px; }
            table.rt { font-size: 11px; }
            table.rt th, table.rt td { padding: 1px 5px; }
            table.rt th { font-size: 10px; }
            .dot { width: 9px; height: 9px; }
            .sec-note { font-size: 10.5px; padding: 1px 7px; }
            .notes { gap: 6px; margin-top: 7px; }
            .note { font-size: 11px; min-height: 0; padding: 4px 7px; }
            .sign { margin-top: 42px; font-size: 11px; }
            .sign .date { margin-top: 6px; }
            .foot { margin-top: 6px; }
        }
    </style>
</head>

<body>
    <?php if (!$print): ?>
        <div class="searchbar noprint">
            <form method="get" class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
                <input name="student_id" class="form-control form-control-sm" style="width:auto" required placeholder="Student ID" value="<?= hc_e($student_id) ?>">
                <select name="exam_type" class="form-select form-select-sm" style="width:auto" required>
                    <option value="" disabled <?= $exam_type === '' ? 'selected' : '' ?>>Select Exam Name</option>
                    <?php foreach (HC_EXAM_TYPES as $x): ?><option <?= $x === $exam_type ? 'selected' : '' ?>><?= hc_e($x) ?></option><?php endforeach; ?>
                </select>
                <select name="academic_year" class="form-select form-select-sm" style="width:auto" required>
                    <?php foreach (hc_academic_years(5) as $y): ?><option <?= $y === $academic_year ? 'selected' : '' ?>><?= hc_e($y) ?></option><?php endforeach; ?>
                </select>
                <select name="lang" id="printLang" class="form-select form-select-sm" style="width:auto" title="Language of the printed card (Google Translate)">
                    <?php foreach ($languages as $code => $label): ?><option value="<?= $code ?>" <?= $code === $lang ? 'selected' : '' ?>><?= hc_e($label) ?></option><?php endforeach; ?>
                </select>
                <button class="btn btn-success btn-sm"><i class="bi bi-search"></i> Search</button>
                <button type="button" class="btn btn-danger btn-sm" onclick="window.print()" <?= $card ? '' : 'disabled' ?>><i class="bi bi-printer"></i> Print</button>
            </form>
            <div class="text-end tr-status mt-1" id="trStatus"><?= $lang !== 'en' ? 'Translating with Google Translate... check the text before printing.' : '' ?></div>
        </div>
    <?php endif; ?>

    <?php if ($problem): ?>
        <div class="alert alert-<?= hc_e($problem[0]) ?> searchbar mt-3"><h5 class="alert-heading"><?= hc_e($problem[1]) ?></h5><p class="mb-0"><?= hc_e($problem[2]) ?></p></div>
    <?php elseif (!$is_search): ?>
        <div class="alert alert-light border searchbar mt-3">Enter a Student ID, exam and academic year to print the holistic progress card. Only submitted cards can be printed.</div>
    <?php endif; ?>

    <?php if ($card):
        $kbs = ($card['student_category'] ?? $card['category']) === 'LG1'; ?>
        <div class="sheet">
            <div class="d-flex justify-content-between align-items-start">
                <div class="org notranslate">
                    <p class="nm"><?= $kbs ? 'KALPANA BUDS SCHOOL' : 'RSSI NGO' ?></p>
                    <p>(A division of Rina Shiksha Sahayak Foundation)</p>
                    <p>NGO-DARPAN Id: WB/2021/0282726, CIN: U80101WB2020NPL237900</p>
                    <p>Email: info@rssi.in, Website: www.rssi.in</p>
                </div>
                <?php if (!empty($card['photourl'])): ?><img src="<?= hc_e($card['photourl']) ?>" width="80" height="80" style="object-fit:cover;border:1px solid #ddd" alt=""><?php endif; ?>
            </div>

            <div class="band">HOLISTIC PROGRESS CARD &middot; DEVELOPMENT PROFILE</div>

            <table class="table det mb-1">
                <tr><td class="k">STUDENT ID</td><td class="v notranslate"><?= hc_e($card['student_id']) ?></td><td class="k">LEARNING GROUP/CLASS</td><td class="v notranslate"><?= hc_e(trim(($card['category'] ?? '') . '/' . ($card['class'] ?? ''), '/')) ?></td></tr>
                <tr><td class="k">NAME OF STUDENT</td><td class="v notranslate"><?= hc_e($card['studentname']) ?></td><td class="k">DATE OF BIRTH</td><td class="v notranslate"><?= !empty($card['dateofbirth']) ? hc_e(date('d/m/Y', strtotime($card['dateofbirth']))) : '' ?></td></tr>
                <tr><td class="k">EXAM</td><td class="v"><?= hc_e($card['exam_type'] . ' ' . $card['academic_year']) ?></td><td class="k">BRANCH</td><td class="v notranslate"><?= hc_e(trim(($card['location'] ?? '') . '-' . ($card['location_name'] ?? ''), '-')) ?></td></tr>
                <?php if ($card['height_cm'] !== null || $card['weight_kg'] !== null): ?>
                    <tr><td class="k">HEIGHT</td><td class="v"><?= $card['height_cm'] !== null ? hc_e(rtrim(rtrim($card['height_cm'], '0'), '.')) . ' cm' : '-' ?></td><td class="k">WEIGHT</td><td class="v"><?= $card['weight_kg'] !== null ? hc_e(rtrim(rtrim($card['weight_kg'], '0'), '.')) . ' kg' : '-' ?></td></tr>
                <?php endif; ?>
            </table>

            <div class="legend text-end">
                <?php foreach ($levels as $n => $t): ?><span><span class="dot" style="background:<?= $levelColors[$n] ?>"></span> <?= hc_e($t) ?></span><?php endforeach; ?>
            </div>

            <?php foreach (hc_template() as $sk => $sec): ?>
                <div class="sec-t"><?= hc_e($sec['title']) ?></div>
                <table class="rt">
                    <tr><th style="text-align:left">Area</th><?php foreach ($levels as $t): ?><th><?= hc_e($t) ?></th><?php endforeach; ?></tr>
                    <?php foreach ($sec['items'] as $ik => $label): $v = (int)($card['ratings'][$ik] ?? 0); ?>
                        <tr>
                            <td><?= hc_e($label) ?></td>
                            <?php foreach ($levels as $n => $t): ?>
                                <td class="m"><?= $v === $n ? '<span class="dot" style="background:' . $levelColors[$n] . '" title="' . hc_e($t) . '"></span>' : '' ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </table>
                <?php if (!empty($card['section_notes'][$sk])): ?><div class="sec-note"><b>Note:</b> <?= hc_e($card['section_notes'][$sk]) ?></div><?php endif; ?>
            <?php endforeach; ?>

            <div class="notes">
                <?php foreach (hc_long_notes() as $k => [$label]): if ($k === 'parent_suggestions' && empty($card[$k])) continue; ?>
                    <div class="note"><b><?= hc_e($label) ?></b><div><?= hc_e($card[$k] ?? '') ?></div></div>
                <?php endforeach; ?>
            </div>

            <div class="sign-wrap">
            <div class="sign">
                <div>Class Teacher<small class="notranslate"><?= hc_e($card['teacher_name'] ?: $card['teacher_id']) ?></small><div class="date">Date:</div></div>
                <div>Centre In-charge<small>&nbsp;</small><div class="date">Date:</div></div>
                <div>Parent / Guardian<small>&nbsp;</small><div class="date">Date:</div></div>
            </div>
            <div class="foot">
                <span>Prepared by the class teacher on <?= hc_e(date('d/m/Y', strtotime($card['submitted_on']))) ?></span>
                <span>Generated on <?= hc_e(date('d/m/Y')) ?></span>
            </div>
            </div>
        </div>
    <?php endif; ?>
    <div id="google_translate_element"></div>
    <script>
        // Language for printing: Google Translate reads the "googtrans" cookie, so set it and reload once
        (function() {
            const want = <?= json_encode($lang) ?>;
            const cur = (document.cookie.match(/(?:^|; )googtrans=([^;]*)/) || [])[1] || '';
            const target = want === 'en' ? '' : '/en/' + want;
            const host = location.hostname;
            const setCookie = v => {
                const exp = v ? '' : ';expires=Thu, 01 Jan 1970 00:00:00 GMT';
                document.cookie = 'googtrans=' + v + ';path=/' + exp;
                if (host.indexOf('.') > 0) document.cookie = 'googtrans=' + v + ';path=/;domain=.' + host.replace(/^www\./, '') + exp;
            };
            if (decodeURIComponent(cur) !== target) {
                setCookie(target);
                // reload once so Google Translate picks the language up (never loop if cookies are blocked)
                let tried = '';
                try { tried = sessionStorage.getItem('hcLangTried') || ''; } catch (e) {}
                if ((want !== 'en' || cur) && tried !== target) {
                    try { sessionStorage.setItem('hcLangTried', target); } catch (e) {}
                    location.reload();
                    return;
                }
            }
            const sel = document.getElementById('printLang');
            if (sel) sel.addEventListener('change', () => {   // switch language without searching again
                const u = new URL(location.href); u.searchParams.set('lang', sel.value); location.href = u.toString();
            });
            if (want !== 'en') {
                window.googleTranslateElementInit = function() {
                    new google.translate.TranslateElement({ pageLanguage: 'en', includedLanguages: <?= json_encode(implode(',', array_keys($languages))) ?>, autoDisplay: false }, 'google_translate_element');
                };
                const sc = document.createElement('script');
                sc.src = 'https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit';
                sc.onerror = () => { const t = document.getElementById('trStatus'); if (t) t.textContent = 'Google Translate could not be loaded, so the card is shown in English.'; };
                document.body.appendChild(sc);
                // Tell the user when the translation has been applied
                const st = document.getElementById('trStatus');
                const obs = new MutationObserver(() => {
                    if (document.documentElement.classList.contains('translated-ltr') || document.documentElement.classList.contains('translated-rtl')) {
                        if (st) st.textContent = 'Translated with Google Translate. Please check the text before printing.';
                        obs.disconnect();
                    }
                });
                obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
            }
        })();
    </script>
</body>

</html>
