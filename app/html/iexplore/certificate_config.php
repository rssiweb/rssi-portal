<?php

/**
 * Certificate Configuration & Shared Eligibility Helpers
 *
 * To switch the certificate design anytime:
 *   1. Change 'active_template' below to any file name inside certificate_templates/ (without .php),
 *      e.g. 'classic_gold' or 'modern_royal'.
 *   2. Or create a new PHP file in certificate_templates/ using $certData and point 'active_template' to it.
 */
$certConfig = [
    'active_template'    => 'modern_royal', // 'classic_gold' or 'modern_royal'
    'issuer_name'        => 'Rina Shiksha Sahayak Foundation',
    'issuer_tagline'     => 'Empowering Education & Skill Excellence',
    'portal_name'        => 'iExplore Online Certification Portal',
    'signatory_name'     => '',
    'signatory_title'    => 'CHRO, Rina Shiksha Sahayak Foundation',
    'logo_path'          => '', // Optional relative/URL path, e.g. '../img/logo.png'
    'signature_path'     => 'img\neel_full-removebg-preview.png', // Optional relative/URL path to signature image
    'certificate_prefix' => 'RSSF-CERT',
];

/**
 * Compute percentage achieved from score and total_questions.
 * Assumes test_user_exams.score stores marks/correct count out of total_questions.
 */
function certCalculatePercentage($score, $totalQuestions): ?float
{
    if ($score === null || $score === '' || !is_numeric($score)) {
        return null;
    }
    $tq = (int)$totalQuestions;
    if ($tq <= 0) {
        return null;
    }
    return round(((float)$score / $tq) * 100, 2);
}

/**
 * Check whether an exam attempt qualifies for a certificate.
 */
function certIsEligible($sessionStatus, $isCertificationCourse, $masteryScore, $score, $totalQuestions): bool
{
    if ($sessionStatus !== 'submitted') {
        return false;
    }
    $isCert = ($isCertificationCourse === true || $isCertificationCourse === 't');
    if (!$isCert || $masteryScore === null || $masteryScore === '') {
        return false;
    }
    $pct = certCalculatePercentage($score, $totalQuestions);
    if ($pct === null) {
        return false;
    }
    return $pct >= (float)$masteryScore;
}

function certFormatPercent(?float $val): string
{
    if ($val === null) {
        return '';
    }
    return rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '%';
}
