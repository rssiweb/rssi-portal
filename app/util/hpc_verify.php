<?php
/*
 * Holistic Progress Card verification (the QR code on the card) uses the student's Scode: the random code on the
 * student record (Admission Admin → Scode), the same kind of code the other public verification pages use.
 * The QR opens verify.php?scode=…&y=<session>. Nobody can guess another child's Scode, so changing the link
 * does not open someone else's record. Used by rssi-member/print-result-v2.php and verify.php.
 */

const HPCV_BASE = 'https://login.rssi.in/verify.php';

/**
 * The student's Scode; when the student has none yet, a new one is made (16 random hex characters, the same
 * format as the Generate button in Admission Admin) and saved.
 */
function hpcv_scode($con, string $studentId): string
{
    $r = pg_query_params($con, "SELECT COALESCE(scode, '') FROM rssimyprofile_student WHERE student_id = $1", [$studentId]);
    if (!$r || !pg_num_rows($r)) return '';
    $code = trim((string) pg_fetch_result($r, 0, 0));
    if ($code !== '') return $code;
    for ($i = 0; $i < 5; $i++) {
        $new = bin2hex(random_bytes(8));
        $dup = pg_query_params($con, "SELECT 1 FROM rssimyprofile_student WHERE scode = $1", [$new]);
        if ($dup && pg_num_rows($dup)) continue;
        $u = pg_query_params($con, "UPDATE rssimyprofile_student SET scode = $2 WHERE student_id = $1 AND COALESCE(scode, '') = '' RETURNING scode", [$studentId, $new]);
        if ($u && pg_num_rows($u)) return $new;
        // someone set it meanwhile: use theirs
        $r = pg_query_params($con, "SELECT COALESCE(scode, '') FROM rssimyprofile_student WHERE student_id = $1", [$studentId]);
        return $r && pg_num_rows($r) ? trim((string) pg_fetch_result($r, 0, 0)) : '';
    }
    return '';
}

function hpcv_url(string $scode, string $academicYear): string
{
    return HPCV_BASE . '?' . http_build_query(['scode' => $scode, 'y' => $academicYear]);
}
