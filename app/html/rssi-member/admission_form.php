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

/*
 * Student admission form (print / save as PDF from the browser). Opened from admission_admin.php.
 * ?get_id=<student id>
 */
date_default_timezone_set('Asia/Kolkata');
$id = strtoupper(trim((string)($_GET['get_id'] ?? '')));
$student = null;
if ($id !== '') {
    $result = pg_query_params($con, "SELECT * FROM rssimyprofile_student WHERE student_id = $1", [$id]);
    if (!$result) {
        echo "An error occurred.\n";
        exit;
    }
    $student = pg_fetch_assoc($result) ?: null;
}

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/** Value or a dash, escaped */
$v = function ($value) use ($h) {
    $value = trim((string)$value);
    return $value === '' ? '<span class="af-empty">&mdash;</span>' : $h($value);
};
$date = fn($d) => !empty($d) && strtotime($d) ? date('d/m/Y', strtotime($d)) : '';
/** Aadhaar shown as XXXX XXXX 1234 */
$aadhaar = function ($n) {
    $n = preg_replace('/\D/', '', (string)$n);
    return strlen($n) === 12 ? 'XXXX XXXX ' . substr($n, -4) : '';
};
$s = $student ?? [];
$isBuds = ($s['category'] ?? '') === 'LG1';
$orgName = $isBuds ? 'KALPANA BUDS SCHOOL' : 'RSSI NGO';
$verifyUrl = $student ? 'https://login.rssi.in/rssi-student/verification.php?get_id=' . urlencode($student['student_id']) : '';
$guardian = trim(($s['guardiansname'] ?? '') . (!empty($s['relationwithstudent']) ? ' (' . $s['relationwithstudent'] . ')' : ''));
$emergency = trim(($s['emergency_contact_name'] ?? '') . (!empty($s['emergency_contact_relation']) ? ' (' . $s['emergency_contact_relation'] . ')' : ''));
$classText = trim(($s['class'] ?? '') . (!empty($s['division']) ? ' - ' . $s['division'] : ''));
// Branch: preferredbranch holds the office_locations id; show it as "id - name" (same as print-result.php)
$branchText = '';
if (!empty($s['preferredbranch'])) {
    $branchText = (string)$s['preferredbranch'];
    $bn = @pg_query_params($con, "SELECT name FROM office_locations WHERE id::text = $1", [(string)$s['preferredbranch']]);
    if ($bn && ($bnRow = pg_fetch_assoc($bn)) && $bnRow['name'] !== '') $branchText .= ' - ' . $bnRow['name'];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <title>Admission Form<?= $student ? ' - ' . $h($student['student_id']) : '' ?></title>
    <style>
        @page {
            size: A4;
            margin: 10mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #eef1f6;
            color: #1f2933;
            font-family: "Segoe UI", Roboto, Arial, sans-serif;
            font-size: 12px;
        }

        /* screen toolbar */
        .af-bar {
            max-width: 210mm;
            margin: 18px auto 12px;
            display: flex;
            gap: 8px;
            justify-content: flex-end;
            align-items: center;
        }

        .af-bar input {
            padding: 7px 10px;
            border: 1px solid #c9d0da;
            border-radius: 6px;
            width: 200px;
            font-size: 14px;
        }

        .af-bar button {
            padding: 7px 14px;
            border-radius: 6px;
            border: 1px solid transparent;
            font-size: 14px;
            cursor: pointer;
        }

        .af-search {
            background: #fff;
            border-color: #c9d0da !important;
            color: #1f2933;
        }

        .af-print {
            background: #1d3557;
            color: #fff;
        }

        .af-msg {
            max-width: 210mm;
            margin: 30px auto;
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            color: #6b7280;
            text-align: center;
        }

        /* the sheet */
        .af-sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto 30px;
            background: #fff;
            padding: 11mm 12mm 10mm;
            position: relative;
            box-shadow: 0 2px 14px rgba(0, 0, 0, .12);
        }

        .af-watermark {
            position: absolute;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            pointer-events: none;
            z-index: 0;
        }

        .af-watermark img {
            width: 70%;
            opacity: .05;
            transform: rotate(-25deg);
        }

        .af-sheet>*:not(.af-watermark) {
            position: relative;
            z-index: 1;
        }

        .af-head {
            display: grid;
            grid-template-columns: 46mm 1fr 26mm;
            gap: 4mm;
            align-items: center;
            padding-bottom: 3mm;
            border-bottom: 2.5px solid #1d3557;
        }

        .af-head .logo img {
            width: 44mm;
            height: auto;
        }

        .af-org {
            text-align: center;
        }

        .af-org .name {
            font-size: 21px;
            font-weight: 800;
            letter-spacing: .06em;
            color: #1d3557;
        }

        .af-org .sub {
            font-size: 11.5px;
            color: #374151;
            margin-top: 1px;
        }

        .af-org .reg {
            font-size: 10.5px;
            color: #4b5563;
            margin-top: 3px;
        }

        .af-qr {
            text-align: center;
            font-size: 8.5px;
            color: #6b7280;
            line-height: 1.2;
        }

        .af-qr img {
            width: 22mm;
            height: 22mm;
            display: block;
            margin: 0 auto 2px;
        }

        .af-rule2 {
            border-bottom: 1px solid #1d3557;
            margin-top: 1.2mm;
        }

        .af-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin: 4mm 0 3mm;
        }

        .af-title h1 {
            margin: 0;
            font-size: 17px;
            letter-spacing: .18em;
            color: #1d3557;
            font-weight: 800;
        }

        .af-title .meta {
            display: flex;
            gap: 3mm;
        }

        .af-title .meta div {
            border: 1px solid #9aa5b1;
            padding: 1.5mm 3mm;
            font-size: 11px;
            min-width: 34mm;
        }

        .af-title .meta span {
            display: block;
            font-size: 8.5px;
            text-transform: uppercase;
            letter-spacing: .06em;
            color: #6b7280;
        }

        .af-title .meta b {
            font-size: 13px;
        }

        .af-sec {
            margin-bottom: 3.2mm;
            break-inside: avoid;
        }

        .af-sec h2 {
            margin: 0;
            font-size: 11px;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #fff;
            background: #1d3557;
            padding: 1.2mm 3mm;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .af-grid {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .af-grid td {
            border: 1px solid #b8c0cc;
            padding: 1.3mm 2.5mm;
            vertical-align: top;
            height: 7mm;
        }

        .af-grid td.l {
            width: 30%;
            background: #f3f5f9;
            color: #4b5563;
            font-size: 11px;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .af-grid td.v {
            font-weight: 600;
            color: #111827;
        }

        .af-grid.four td.l {
            width: 18%;
        }

        .af-empty {
            color: #9aa5b1;
            font-weight: 400;
        }

        .af-top {
            display: grid;
            grid-template-columns: 1fr 35mm;
            gap: 4mm;
        }

        .af-photo {
            width: 35mm;
            height: 45mm;
            border: 1px solid #9aa5b1;
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            font-size: 9px;
            color: #9aa5b1;
            overflow: hidden;
            margin-top: 6.5mm;
        }

        .af-photo img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .af-decl {
            border: 1px solid #b8c0cc;
            padding: 3mm;
            font-size: 11px;
            line-height: 1.5;
            color: #374151;
        }

        .af-signs {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 6mm;
            margin-top: 10mm;
        }

        .af-sign {
            text-align: center;
            font-size: 10.5px;
            color: #374151;
        }

        .af-sign .line {
            border-top: 1px solid #1f2933;
            padding-top: 1.5mm;
        }

        .af-sign .date {
            margin-top: 3mm;
            color: #6b7280;
            font-size: 9.5px;
        }

        .af-office {
            border: 1px dashed #9aa5b1;
            padding: 2.5mm 3mm;
            margin-top: 4mm;
            font-size: 10.5px;
        }

        .af-office b {
            display: block;
            letter-spacing: .08em;
            font-size: 9.5px;
            color: #6b7280;
            margin-bottom: 1.5mm;
        }

        .af-office .row {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4mm;
        }

        .af-office .row div {
            border-bottom: 1px dotted #6b7280;
            padding-bottom: 3mm;
        }

        .af-foot {
            margin-top: 4mm;
            display: flex;
            justify-content: space-between;
            font-size: 9px;
            color: #6b7280;
            border-top: 1px solid #d5dbe3;
            padding-top: 1.5mm;
        }

        @media print {
            body {
                background: #fff;
            }

            .af-bar,
            .af-msg {
                display: none !important;
            }

            .af-sheet {
                box-shadow: none;
                margin: 0;
                width: auto;
                min-height: auto;
                padding: 0;
            }
        }

        @media screen and (max-width: 820px) {
            .af-sheet {
                width: 100%;
                min-height: 0;
                padding: 14px;
            }

            .af-bar {
                padding: 0 10px;
                flex-wrap: wrap;
            }
        }
    </style>
</head>

<body>
    <form method="get" class="af-bar">
        <input name="get_id" placeholder="Enter Student ID" value="<?= $h($id) ?>" required>
        <button type="submit" class="af-search">Search</button>
        <?php if ($student): ?><button type="button" class="af-print" onclick="window.print()">Print / Save as PDF</button><?php endif; ?>
    </form>

    <?php if (!$student): ?>
        <div class="af-msg"><?= $id === '' ? 'Enter a student ID to show the admission form.' : 'No records found for Student ID: ' . $h($id) ?></div>
    <?php else: ?>
        <div class="af-sheet">
            <div class="af-watermark"><img src="../img/logo_bg.png" alt=""></div>

            <!-- Letterhead -->
            <div class="af-head">
                <div class="logo"><img src="../img/logo_bg.png" alt="RSSI"></div>
                <div class="af-org">
                    <div class="name"><?= $h($orgName) ?></div>
                    <div class="sub">(A division of Rina Shiksha Sahayak Foundation)</div>
                    <div class="reg">NGO-DARPAN Id: WB/2021/0282726 &nbsp;|&nbsp; CIN: U80101WB2020NPL237900</div>
                    <div class="reg">Email: info@rssi.in &nbsp;|&nbsp; Website: www.rssi.in</div>
                </div>
                <div class="af-qr">
                    <img src="https://qrcode.tec-it.com/API/QRCode?data=<?= urlencode($verifyUrl) ?>" alt="QR code">
                    Scan to verify
                </div>
            </div>
            <div class="af-rule2"></div>

            <!-- Title -->
            <div class="af-title">
                <h1>STUDENT ADMISSION FORM</h1>
                <div class="meta">
                    <div><span>Student ID</span><b><?= $h($student['student_id']) ?></b></div>
                    <div><span>Date of admission</span><b><?= $v($date($student['doa'] ?? '')) ?></b></div>
                </div>
            </div>

            <!-- 1. Student -->
            <div class="af-top">
                <div class="af-sec">
                    <h2>1. Student details</h2>
                    <table class="af-grid">
                        <tr>
                            <td class="l">Full name</td>
                            <td class="v"><?= $v($s['studentname'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <td class="l">Date of birth</td>
                            <td class="v"><?= $v($date($s['dateofbirth'] ?? '')) ?></td>
                        </tr>
                        <tr>
                            <td class="l">Gender</td>
                            <td class="v"><?= $v($s['gender'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <td class="l">Social category</td>
                            <td class="v"><?= $v($s['caste'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <td class="l">Aadhaar number</td>
                            <td class="v"><?= $v($aadhaar($s['studentaadhar'] ?? '')) ?></td>
                        </tr>
                        <tr>
                            <td class="l">State of domicile</td>
                            <td class="v"><?= $v($s['stateofdomicile'] ?? '') ?></td>
                        </tr>
                    </table>
                </div>
                <div class="af-photo">
                    <?php if (!empty($s['photourl'])): ?>
                        <img src="<?= $h($s['photourl']) ?>" alt="Student photo">
                    <?php else: ?>
                        Affix recent<br>passport size<br>photograph
                    <?php endif; ?>
                </div>
            </div>

            <!-- 2. Parent / guardian -->
            <div class="af-sec">
                <h2>2. Parent / guardian details</h2>
                <table class="af-grid four">
                    <tr>
                        <td class="l">Name (relation)</td>
                        <td class="v"><?= $v($guardian) ?></td>
                        <td class="l">Aadhaar number</td>
                        <td class="v"><?= $v($aadhaar($s['guardianaadhar'] ?? '')) ?></td>
                    </tr>
                    <tr>
                        <td class="l">Family members</td>
                        <td class="v"><?= $v($s['totalnumberoffamilymembers'] ?? '') ?></td>
                        <td class="l">Emergency contact</td>
                        <td class="v"><?= $v(trim($emergency . (!empty($s['emergency_contact_number']) ? ', ' . $s['emergency_contact_number'] : ''), ', ')) ?></td>
                    </tr>
                </table>
            </div>

            <!-- 3. Contact -->
            <div class="af-sec">
                <h2>3. Contact details</h2>
                <table class="af-grid four">
                    <tr>
                        <td class="l">Present address</td>
                        <td class="v" colspan="3"><?= $v($s['postaladdress'] ?? '') ?></td>
                    </tr>
                    <tr>
                        <td class="l">Permanent address</td>
                        <td class="v" colspan="3"><?= $v($s['permanentaddress'] ?? '') ?></td>
                    </tr>
                    <tr>
                        <td class="l">Mobile</td>
                        <td class="v"><?= $v($s['contact'] ?? '') ?></td>
                        <td class="l">Alternate number</td>
                        <td class="v"><?= $v($s['alternate_number'] ?? '') ?></td>
                    </tr>
                    <tr>
                        <td class="l">Email</td>
                        <td class="v" colspan="3"><?= $v($s['emailaddress'] ?? '') ?></td>
                    </tr>
                </table>
            </div>

            <!-- 4. Education / admission -->
            <div class="af-sec">
                <h2>4. Admission &amp; education details</h2>
                <table class="af-grid four">
                    <tr>
                        <td class="l">Class</td>
                        <td class="v"><?= $v($classText) ?></td>
                        <td class="l">Branch / centre</td>
                        <td class="v"><?= $v($branchText) ?></td>
                    </tr>
                    <tr>
                        <td class="l">Type of admission</td>
                        <td class="v"><?= $v($s['type_of_admission'] ?? '') ?></td>
                        <td class="l">Medium</td>
                        <td class="v"><?= $v($s['medium'] ?? '') ?></td>
                    </tr>
                    <tr>
                        <td class="l">Current school</td>
                        <td class="v"><?= $v($s['nameoftheschool'] ?? '') ?></td>
                        <td class="l">Board</td>
                        <td class="v"><?= $v($s['nameoftheboard'] ?? '') ?></td>
                    </tr>
                    <tr>
                        <td class="l">Subjects</td>
                        <td class="v" colspan="3"><?= $v($s['nameofthesubjects'] ?? '') ?></td>
                    </tr>
                </table>
            </div>

            <!-- 5. Declaration -->
            <div class="af-sec">
                <h2>5. Declaration</h2>
                <div class="af-decl">
                    I hereby declare that the information given in this form is true and correct to the best of my knowledge.
                    I agree to follow the rules and regulations of <?= $h($isBuds ? 'Kalpana Buds School' : 'RSSI NGO') ?>
                    and will inform the office of any change in the above details.
                </div>
                <div class="af-signs">
                    <div class="af-sign">
                        <div class="line">Signature of Parent / Guardian</div>
                        <div class="date">Date: ____ / ____ / ________</div>
                    </div>
                    <div class="af-sign">
                        <div class="line">Signature of Centre In-charge</div>
                        <div class="date">Date: ____ / ____ / ________</div>
                    </div>
                    <div class="af-sign">
                        <div class="line">Office seal</div>
                        <div class="date">&nbsp;</div>
                    </div>
                </div>
                <div class="af-office">
                    <b>FOR OFFICE USE ONLY</b>
                    <div class="row">
                        <div>Documents verified by:</div>
                        <div>Admission approved by:</div>
                        <div>Remarks:</div>
                    </div>
                </div>
            </div>

            <div class="af-foot">
                <span>Rina Shiksha Sahayak Foundation &middot; Student ID <?= $h($student['student_id']) ?></span>
                <span>Printed on <?= date('d/m/Y, g:i A') ?></span>
            </div>
        </div>
    <?php endif; ?>
    <script>
        window.addEventListener('beforeprint', function() {
            document.title = 'Admission_Form_<?= $student ? $h($student['student_id']) : 'Student' ?>';
        });
    </script>
</body>

</html>