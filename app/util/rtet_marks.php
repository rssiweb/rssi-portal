<?php
/*
 * Written test (RTET) marks with their full marks and percentage – "18 / 25 · 72%".
 * In RTET each correct answer is 1 mark, so the full marks of an attempt is the number of questions in it.
 * interview.written_test_max (migrations/interview_written_test_max.sql) keeps the full marks with the assessment;
 * for assessments saved before that, the full marks are worked out from the applicant's RTET attempt.
 * Used by technical_interview.php, hr_interview.php, applicant_profile.php and payment-api.php (fetch_rtet).
 */
if (!function_exists('rtet_full_marks')) {

    /** Does interview.written_test_max exist yet? */
    function rtet_has_max_col($con): bool
    {
        static $has = null;
        if ($has === null) {
            $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'interview' AND column_name = 'written_test_max'");
            $has = $r && pg_num_rows($r) > 0;
        }
        return $has;
    }

    /** Full marks of one RTET attempt (test_user_exams.id): the questions given in it, else the exam's question count. */
    function rtet_full_marks_by_exam($con, $userExamId): ?float
    {
        if ($userExamId === null || $userExamId === '') return null;
        $c = pg_query_params($con, "SELECT COUNT(*) FROM test_user_answers WHERE user_exam_id::text = $1::text", [(string)$userExamId]);
        $n = $c ? (int)pg_fetch_result($c, 0, 0) : 0;
        if ($n > 0) return (float)$n;
        $t = pg_query_params($con, "SELECT e.total_questions FROM test_user_exams ue JOIN test_exams e ON e.id = ue.exam_id WHERE ue.id::text = $1::text", [(string)$userExamId]);
        $q = ($t && pg_num_rows($t) > 0) ? pg_fetch_result($t, 0, 0) : null;
        return $q ? (float)$q : null;
    }

    /** Link to the exam analysis of the applicant's RTET, or null until the exam is completed. */
    function rtet_analysis_url($con, string $applicationNumber): ?string
    {
        $r = pg_query_params($con, "SELECT us.id, us.auth_code
                                    FROM signup s
                                    JOIN test_user_sessions us ON us.id::text = s.rtet_session_id::text
                                    WHERE s.application_number = $1 AND us.status = 'submitted' LIMIT 1", [$applicationNumber]);
        $x = ($r && pg_num_rows($r) > 0) ? pg_fetch_assoc($r) : null;
        if (!$x) return null;
        return 'redirect_iexplore.php?path=exam_analysis&session_name=' . urlencode((string)$x['id']) . '&auth_code=' . urlencode((string)$x['auth_code']);
    }

    /** Full marks of the applicant's RTET attempt, or null when there is no attempt. */
    function rtet_full_marks($con, string $applicationNumber): ?float
    {
        // ids are compared as text: the id columns are not the same type everywhere
        $r = pg_query_params($con, "SELECT us.user_exam_id
                                    FROM signup s
                                    JOIN test_user_sessions us ON us.id::text = s.rtet_session_id::text
                                    WHERE s.application_number = $1 AND s.rtet_session_id IS NOT NULL LIMIT 1", [$applicationNumber]);
        $x = ($r && pg_num_rows($r) > 0) ? pg_fetch_result($r, 0, 0) : null;
        return rtet_full_marks_by_exam($con, $x);
    }

    /** Full marks of a saved assessment: the stored value, else from RTET. */
    function rtet_max_for($con, array $interview, string $applicationNumber): ?float
    {
        if (isset($interview['written_test_max']) && $interview['written_test_max'] !== '' && (float)$interview['written_test_max'] > 0) return (float)$interview['written_test_max'];
        if ($interview['written_test'] === null || $interview['written_test'] === '') return null;
        return rtet_full_marks($con, $applicationNumber);
    }

    /** "18 / 25 · 72%" (text); null marks give null; unknown full marks give "18 (full marks not recorded)". */
    function rtet_fmt($marks, ?float $max): ?string
    {
        if ($marks === null || $marks === '') return null;
        $m = (float)$marks;
        $n = fn($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        if (!$max || $max <= 0) return $n($m) . ' (full marks not recorded)';
        return $n($m) . ' / ' . $n($max) . ' · ' . round($m / $max * 100) . '%';
    }
}
