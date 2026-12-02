<?php

/**
 * Certificate Template: Classic Gold
 * Available variable: $certData
 */
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// Build the public verification URL for this certificate.
$baseUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/iexplore/verify_certificate.php';
$verifyUrl = $baseUrl . '?id=' . rawurlencode($certData['certificate_no']);
function cert_asset_src(string $p): string
{
    if ($p === '') return '';
    if (is_file($p)) {
        $mime = @mime_content_type($p) ?: 'image/png';
        return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($p));
    }
    return $p;
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Certificate - <?= $e($certData['exam_name']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@600;700&family=Great+Vibes&family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        @page {
            size: A4 landscape;
            margin: 0;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: #e9edf3;
            font-family: 'Poppins', Arial, sans-serif;
            color: #1c2838;
        }

        .cert-toolbar {
            max-width: 1050px;
            margin: 0 auto 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .cert-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #1e293b;
        }

        .cert-btn-primary {
            background: #1b3b6f;
            border-color: #1b3b6f;
            color: #fff;
        }

        .cert-btn-primary:hover {
            background: #142d56;
        }

        .cert-sheet {
            width: 297mm;
            height: 210mm;
            margin: 0 auto;
            background: #fffdf7;
            padding: 12mm;
            box-shadow: 0 12px 36px rgba(15, 23, 42, 0.16);
            position: relative;
        }

        .cert-border-outer {
            width: 100%;
            height: 100%;
            border: 4px solid #1b3b6f;
            padding: 4mm;
            position: relative;
        }

        .cert-border-inner {
            width: 100%;
            height: 100%;
            border: 2px solid #c59b38;
            padding: 10mm 16mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            text-align: center;
            background: radial-gradient(circle at center, #ffffff 45%, #fbf6e8 100%);
        }

        .cert-issuer-wrap {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }

        .cert-logo-img {
            max-height: 54px;
            margin-bottom: 4px;
        }

        .cert-issuer-name {
            font-family: 'Cinzel', Georgia, serif;
            font-size: 23px;
            font-weight: 700;
            letter-spacing: 1.5px;
            color: #1b3b6f;
            text-transform: uppercase;
        }

        .cert-issuer-tag {
            font-size: 12px;
            color: #6b7280;
            letter-spacing: 0.5px;
        }

        .cert-heading {
            font-family: 'Cinzel', Georgia, serif;
            font-size: 36px;
            font-weight: 700;
            color: #b48324;
            letter-spacing: 3px;
            margin: 8px 0 2px;
            text-transform: uppercase;
        }

        .cert-subheading {
            font-size: 13px;
            letter-spacing: 2px;
            text-transform: uppercase;
            color: #475569;
            margin-bottom: 10px;
        }

        .cert-present-line {
            font-size: 14px;
            color: #475569;
            margin: 4px 0;
        }

        .cert-candidate-name {
            font-family: 'Great Vibes', Georgia, cursive;
            font-size: 48px;
            color: #1b3b6f;
            margin: 2px auto 6px;
            padding: 0 28px 4px;
            border-bottom: 2px solid #d4af37;
            display: inline-block;
            min-width: 360px;
        }

        .cert-body-copy {
            font-size: 15px;
            line-height: 1.7;
            color: #334155;
            max-width: 740px;
            margin: 6px auto 0;
        }

        .cert-course-title {
            font-size: 20px;
            font-weight: 700;
            color: #1b3b6f;
            margin: 6px 0;
        }

        .cert-score-pill {
            display: inline-block;
            margin-top: 8px;
            padding: 5px 18px;
            border-radius: 999px;
            background: #eef4ff;
            border: 1px solid #bfd3f2;
            color: #1b3b6f;
            font-size: 13px;
            font-weight: 600;
        }

        .cert-footer {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            padding-top: 10px;
            gap: 20px;
        }

        .cert-meta-col {
            width: 230px;
            text-align: center;
            font-size: 12.5px;
            color: #334155;
        }

        .cert-line {
            border-top: 1.5px solid #475569;
            padding-top: 6px;
            margin-top: 8px;
            font-weight: 600;
        }

        .cert-seal {
            width: 88px;
            height: 88px;
            border-radius: 50%;
            border: 3px double #b48324;
            background: linear-gradient(145deg, #fff6d6, #e8c766);
            color: #6b4c0e;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-family: 'Cinzel', serif;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.7px;
            line-height: 1.25;
            box-shadow: 0 3px 10px rgba(180, 131, 36, 0.25);
        }

        .cert-id-line {
            font-size: 11px;
            color: #64748b;
            margin-top: 4px;
        }

        @media print {
            body {
                padding: 0;
                background: #fff;
            }

            .no-print {
                display: none !important;
            }

            .cert-sheet {
                box-shadow: none;
                margin: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }

        /* Verify block - centered under the seal */
        .cert-verify-block {
            margin-top: 12px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }

        .cert-id-text {
            font-size: 11px;
            color: #334155;
            line-height: 1.35;
            text-align: center;
        }

        .cert-id-text strong {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 11.5px;
            color: #1b3b6f;
            letter-spacing: 0.3px;
        }

        .cert-qr img {
            display: block;
            background: #fff;
            padding: 3px;
            border-radius: 4px;
            border: 1px solid #cbd5e1;
        }

        .verify-hint {
            font-size: 8.5px;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #6b7280;
            text-align: center;
        }
    </style>
</head>

<body>
    <div class="cert-toolbar no-print">
        <a href="<?= $e($certData['back_url'] ?? 'my_exam.php') ?>" class="cert-btn">
            &larr; <?= $e($certData['back_label'] ?? 'Back to My Exams') ?>
        </a>
        <div style="display:flex; gap:10px; align-items:center;">
            <span style="font-size:12.5px; color:#475569;">Tip: Choose <strong>Save as PDF</strong> in the print dialog.</span>
            <button type="button" class="cert-btn cert-btn-primary" onclick="window.print()">Download Certificate (PDF)</button>
        </div>
    </div>

    <div class="cert-sheet">
        <div class="cert-border-outer">
            <div class="cert-border-inner">
                <div class="cert-issuer-wrap">
                    <?php if (!empty($certData['logo_path'])): ?>
                        <img src="<?= $e($certData['logo_path']) ?>" alt="Logo" class="cert-logo-img">
                    <?php endif; ?>
                    <div class="cert-issuer-name"><?= $e($certData['issuer_name']) ?></div>
                    <div class="cert-issuer-tag"><?= $e($certData['issuer_tagline']) ?></div>
                </div>

                <div>
                    <div class="cert-heading">Certificate of Achievement</div>
                    <div class="cert-subheading">Issued under <?= $e($certData['portal_name']) ?></div>
                    <div class="cert-present-line">This is to proudly certify that</div>
                    <div class="cert-candidate-name"><?= $e($certData['candidate_name']) ?></div>
                    <div class="cert-body-copy">
                        has successfully completed the certification assessment
                        <div class="cert-course-title"><?= $e($certData['exam_name']) ?></div>
                        achieving mastery in accordance with the standards set by <strong><?= $e($certData['issuer_name']) ?></strong>.
                    </div>
                    <div class="cert-score-pill">
                        Score Achieved: <?= $e($certData['percentage_text']) ?> (Required Mastery: <?= $e($certData['mastery_text']) ?>)
                    </div>
                </div>

                <div>
                    <div class="cert-footer">
                        <!-- Left Column: Date -->
                        <div class="cert-meta-col">
                            <div style="font-weight:600; margin-bottom:4px;"><?= $e($certData['issued_date']) ?></div>
                            <div class="cert-line">Date of Issue</div>
                        </div>

                        <!-- Center Column: Seal + QR Code -->
                        <div class="cert-meta-col">
                            <div class="cert-seal" style="margin: 0 auto;">
                                <span>VERIFIED</span>
                                <span>CERTIFIED</span>
                                <span>RSSF</span>
                            </div>
                            <div class="cert-verify-block">
                                <div class="cert-id-text">
                                    Certificate No: <strong><?= $e($certData['certificate_no']) ?></strong>
                                </div>
                                <div class="cert-qr">
                                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=90x90&data=<?= urlencode($verifyUrl) ?>"
                                        alt="QR code to verify certificate <?= $e($certData['certificate_no']) ?>"
                                        width="90" height="90">
                                </div>
                                <div class="verify-hint">Scan to verify</div>
                            </div>
                        </div>

                        <!-- Right Column: Signature -->
                        <div class="cert-meta-col">
                            <?php if (!empty($certData['signature_path'])): ?>
                                <img src="<?= $e(cert_asset_src($certData['signature_path'] ?? '')) ?>" alt="Signature" style="max-height:42px; display:block; margin:0 auto;">
                            <?php else: ?>
                                <div style="font-family:'Great Vibes', cursive; font-size:24px; color:#1b3b6f;"><?= $e($certData['signatory_name']) ?></div>
                            <?php endif; ?>
                            <div class="cert-line"><?= $e($certData['signatory_title']) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>

</html>