<?php

/**
 * Certificate Template: Modern Royal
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
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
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
            background: #eef2f6;
            font-family: 'Poppins', Arial, sans-serif;
            color: #111827;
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
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #1e293b;
        }

        .cert-btn-primary {
            background: #3730a3;
            border-color: #3730a3;
            color: #fff;
        }

        .cert-sheet {
            width: 297mm;
            height: 210mm;
            margin: 0 auto;
            background: #fff;
            box-shadow: 0 14px 40px rgba(15, 23, 42, 0.16);
            display: flex;
            overflow: hidden;
        }

        .cert-side-accent {
            width: 24mm;
            background: linear-gradient(180deg, #1e1b4b 0%, #4f46e5 55%, #059669 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            writing-mode: vertical-rl;
            transform: rotate(180deg);
            font-size: 12px;
            letter-spacing: 4px;
            font-weight: 600;
            text-transform: uppercase;
        }

        .cert-main {
            flex: 1;
            padding: 16mm 20mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            border-top: 6px solid #3730a3;
            border-right: 6px solid #3730a3;
            border-bottom: 6px solid #3730a3;
        }

        .cert-top-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 12px;
        }

        .cert-org {
            font-size: 20px;
            font-weight: 700;
            color: #3730a3;
        }

        .cert-org-sub {
            font-size: 12px;
            color: #6b7280;
        }

        .cert-badge {
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
        }

        .cert-label {
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 2.5px;
            color: #4f46e5;
            font-weight: 600;
        }

        .cert-title {
            font-size: 38px;
            font-weight: 700;
            color: #111827;
            margin: 4px 0 18px;
        }

        .cert-recipient {
            font-size: 34px;
            font-weight: 700;
            color: #3730a3;
            margin: 6px 0 12px;
        }

        .cert-desc {
            font-size: 15px;
            color: #374151;
            line-height: 1.7;
            max-width: 720px;
        }

        .cert-course {
            font-size: 21px;
            font-weight: 700;
            color: #111827;
            margin: 8px 0;
        }

        .cert-bottom-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            border-top: 1px solid #e5e7eb;
            padding-top: 14px;
        }

        .cert-sign-line {
            border-top: 1.5px solid #374151;
            padding-top: 6px;
            margin-top: 8px;
            font-size: 12.5px;
            font-weight: 600;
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

        .cert-id-block {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-top: 12px;
        }

        .cert-id {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .cert-id .label {
            font-size: 0.72rem;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #64748b;
        }

        .cert-id .value {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 1.05rem;
            font-weight: 700;
            color: #0f172a;
        }

        .cert-qr {
            text-align: center;
            line-height: 1.1;
        }

        .cert-qr img {
            display: block;
            background: #fff;
            padding: 4px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }

        .cert-qr .qr-caption {
            display: block;
            margin-top: 4px;
            font-size: 0.68rem;
            letter-spacing: .05em;
            text-transform: uppercase;
            color: #64748b;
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
        <div class="cert-side-accent">OFFICIAL CERTIFICATION</div>
        <div class="cert-main">
            <div class="cert-top-row">
                <div>
                    <div class="cert-org"><?= $e($certData['issuer_name']) ?></div>
                    <div class="cert-org-sub"><?= $e($certData['portal_name']) ?></div>
                </div>
                <div class="cert-badge">Mastery Achieved: <?= $e($certData['percentage_text']) ?></div>
            </div>

            <div>
                <div class="cert-label">Certificate of Mastery</div>
                <div class="cert-title">Certificate of Completion</div>
                <div style="font-size:14px; color:#6b7280;">Awarded to</div>
                <div class="cert-recipient"><?= $e($certData['candidate_name']) ?></div>
                <div class="cert-desc">
                    for successfully passing the certification assessment
                    <div class="cert-course"><?= $e($certData['exam_name']) ?></div>
                    with a score of <strong><?= $e($certData['percentage_text']) ?></strong> (minimum required mastery: <?= $e($certData['mastery_text']) ?>),
                    issued by <strong><?= $e($certData['issuer_name']) ?></strong>.
                </div>
            </div>

            <div class="cert-bottom-row">
                <div>
                    <div style="font-size:13px; font-weight:600;"><?= $e($certData['issued_date']) ?></div>
                    <div class="cert-sign-line">Date of Issue</div>
                </div>
                <div class="cert-id-block">
                    <div class="cert-id">
                        <span class="label">Certificate ID</span>
                        <span class="value"><?= htmlspecialchars($certData['certificate_no']) ?></span>
                    </div>
                    <div class="cert-qr">
                        <img src="https://api.qrserver.com/v1/create-qr-code/?size=140x140&data=<?= urlencode($verifyUrl) ?>"
                            alt="Scan to verify <?= htmlspecialchars($certData['certificate_no']) ?>"
                            width="140" height="140">
                        <span class="qr-caption">Scan to verify</span>
                    </div>
                </div>
                <div style="text-align:right; min-width:220px;">
                    <?php if (!empty($certData['signature_path'])): ?>
                        <img src="<?= $e(cert_asset_src($certData['signature_path'])) ?>" alt="Signature" style="max-height:40px;">
                    <?php else: ?>
                        <div style="font-size:14px; font-weight:600; color:#3730a3;"><?= $e($certData['signatory_name']) ?></div>
                    <?php endif; ?>
                    <div class="cert-sign-line"><?= $e($certData['signatory_title']) ?></div>
                </div>
            </div>
        </div>
    </div>
</body>

</html>