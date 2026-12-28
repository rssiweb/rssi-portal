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

    /** Does interview.written_test_source exist yet? (migrations/interview_written_test_source.sql) */
    function rtet_has_source_col($con): bool
    {
        static $has = null;
        if ($has === null) {
            $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'interview' AND column_name = 'written_test_source'");
            $has = $r && pg_num_rows($r) > 0;
        }
        return $has;
    }

    /** The applicant's completed RTET: ['score' => marks, 'max' => full marks, 'url' => exam analysis link], or null until it is completed. */
    function rtet_result($con, string $applicationNumber): ?array
    {
        $r = pg_query_params($con, "SELECT us.id, us.auth_code, us.user_exam_id, ue.score
                                    FROM signup s
                                    JOIN test_user_sessions us ON us.id::text = s.rtet_session_id::text
                                    JOIN test_user_exams ue ON ue.id::text = us.user_exam_id::text
                                    WHERE s.application_number = $1 AND us.status = 'submitted' LIMIT 1", [$applicationNumber]);
        $x = ($r && pg_num_rows($r) > 0) ? pg_fetch_assoc($r) : null;
        if (!$x || $x['score'] === null || $x['score'] === '') return null;
        return [
            'score' => (float)$x['score'],
            'max' => rtet_full_marks_by_exam($con, $x['user_exam_id']),
            'url' => 'redirect_iexplore.php?path=exam_analysis&session_name=' . urlencode((string)$x['id']) . '&auth_code=' . urlencode((string)$x['auth_code']),
        ];
    }

    /** State of the applicant's RTET: 'none' (not set yet), 'pending' (not started), 'active' (in progress) or 'submitted'. */
    function rtet_status($con, string $applicationNumber): string
    {
        $r = pg_query_params($con, "SELECT us.status
                                    FROM signup s
                                    JOIN test_user_sessions us ON us.id::text = s.rtet_session_id::text
                                    WHERE s.application_number = $1 LIMIT 1", [$applicationNumber]);
        $x = ($r && pg_num_rows($r) > 0) ? (string)pg_fetch_result($r, 0, 0) : '';
        return in_array($x, ['pending', 'active', 'submitted'], true) ? $x : 'none';
    }

    /** "16 / 30 · 53%" for an RTET result from rtet_result(). */
    function rtet_result_text(array $res): string
    {
        return (string)rtet_fmt($res['score'], $res['max']);
    }

    /**
     * Short summary of the applicant's completed RTET for the interview panel, or null until it is completed.
     * Counted the same way as iexplore/exam_analysis.php: a blank answer is skipped, else right or wrong against the question's correct option.
     */
    function rtet_summary($con, string $applicationNumber): ?array
    {
        $r = pg_query_params($con, "SELECT us.id AS session_id, us.auth_code, us.user_exam_id, us.session_start, us.session_end,
                                           ue.score, e.name AS exam_name, e.total_duration, e.mastery_score, e.total_questions
                                    FROM signup s
                                    JOIN test_user_sessions us ON us.id::text = s.rtet_session_id::text
                                    JOIN test_user_exams ue ON ue.id::text = us.user_exam_id::text
                                    JOIN test_exams e ON e.id = ue.exam_id
                                    WHERE s.application_number = $1 AND us.status = 'submitted' LIMIT 1", [$applicationNumber]);
        $x = ($r && pg_num_rows($r) > 0) ? pg_fetch_assoc($r) : null;
        if (!$x || $x['score'] === null || $x['score'] === '') return null;

        $sum = [
            'score' => (float)$x['score'], 'max' => null, 'pct' => null,
            'exam' => (string)$x['exam_name'], 'session' => (string)$x['session_id'],
            'url' => 'redirect_iexplore.php?path=exam_analysis&session_name=' . urlencode((string)$x['session_id']) . '&auth_code=' . urlencode((string)$x['auth_code']),
            'taken' => $x['session_end'] ?: null,
            'usedMin' => null, 'allowedMin' => $x['total_duration'] !== null && $x['total_duration'] !== '' ? (int)$x['total_duration'] : null,
            'pass' => $x['mastery_score'] !== null && $x['mastery_score'] !== '' ? (float)$x['mastery_score'] : null,
            'right' => 0, 'wrong' => 0, 'skipped' => 0, 'answered' => 0, 'strong' => null, 'weak' => null,
        ];
        if (!empty($x['session_start']) && !empty($x['session_end'])) {
            $sum['usedMin'] = max(0, (strtotime($x['session_end']) - strtotime($x['session_start'])) / 60);
        }

        // answers by category
        $a = pg_query_params($con, "SELECT COALESCE(c.name, 'General') AS cat, q.correct_option, ua.selected_option
                                    FROM test_user_answers ua
                                    JOIN test_questions q ON q.id = ua.question_id
                                    LEFT JOIN test_categories c ON c.id = q.category_id
                                    WHERE ua.user_exam_id::text = $1::text", [(string)$x['user_exam_id']]);
        $cats = [];
        foreach (($a ? pg_fetch_all($a) : []) ?: [] as $row) {
            $sum['answered']++;
            $c = &$cats[$row['cat']];
            $c = $c ?? ['name' => $row['cat'], 'total' => 0, 'right' => 0];
            $c['total']++;
            if ($row['selected_option'] === null || $row['selected_option'] === '') $sum['skipped']++;
            elseif ($row['selected_option'] === $row['correct_option']) { $sum['right']++; $c['right']++; }
            else $sum['wrong']++;
            unset($c);
        }
        $sum['max'] = $sum['answered'] > 0 ? (float)$sum['answered'] : ($x['total_questions'] ? (float)$x['total_questions'] : null);
        if ($sum['max']) $sum['pct'] = round($sum['score'] / $sum['max'] * 100);

        // strongest and weakest topic – only when there is more than one
        if (count($cats) > 1) {
            $list = array_values($cats);
            foreach ($list as &$c) $c['pct'] = $c['right'] / $c['total'];
            unset($c);
            usort($list, fn($p, $q) => [$q['pct'], $q['total']] <=> [$p['pct'], $p['total']]);
            $sum['strong'] = $list[0];
            $weak = $list[count($list) - 1];
            if ($weak['pct'] < $list[0]['pct']) $sum['weak'] = $weak;
        }
        return $sum;
    }

    /** The panel's view of rtet_summary(): one compact card – result, bar, one line of facts and the analysis link. */
    function rtet_summary_html(array $s): string
    {
        $h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
        $n = fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
        $hasPass = $s['pass'] !== null && $s['pct'] !== null;

        $out = '<div class="ti-rt"><div class="ti-rt-top">'
            . '<span class="ti-rt-score">' . $h($n($s['score'])) . ($s['max'] ? ' <small>/ ' . $h($n($s['max'])) . '</small>' : '') . '</span>'
            . ($s['pct'] !== null ? '<span class="ti-rt-pct">' . $h($s['pct']) . '%</span>' : '');
        if ($hasPass) {
            $out .= $s['pct'] >= $s['pass']
                ? '<span class="ti-chip ok">Passed · pass mark ' . $h($n($s['pass'])) . '%</span>'
                : '<span class="ti-chip waiting">Below pass mark ' . $h($n($s['pass'])) . '%</span>';
        }
        $out .= '<a class="ti-an" href="' . $h($s['url']) . '" target="_blank" rel="noopener">View exam analysis <i class="bi bi-box-arrow-up-right"></i></a></div>';

        // bar, with a tick at the pass mark when the exam has one
        if ($s['pct'] !== null) {
            $out .= '<div class="ti-rt-bar"><span style="width:' . max(0, min(100, (int)$s['pct'])) . '%"></span>'
                . ($hasPass ? '<i style="left:' . max(0, min(100, (float)$s['pass'])) . '%" title="Pass mark ' . $h($n($s['pass'])) . '%"></i>' : '') . '</div>';
        }

        // one quiet line of facts – only what is known
        $facts = [];
        if ($s['answered'] > 0) {
            $facts[] = $s['right'] . ' correct';
            $facts[] = $s['wrong'] . ' wrong';
            $facts[] = $s['skipped'] . ' skipped';
        }
        if ($s['usedMin'] !== null) {
            $facts[] = $s['usedMin'] < 1 ? 'under a minute' : (int)round($s['usedMin']) . ($s['allowedMin'] ? ' of ' . $s['allowedMin'] : '') . ' min';
        }
        if ($s['taken']) $facts[] = date('j M Y', strtotime($s['taken']));
        if ($facts) $out .= '<div class="ti-rt-facts">' . $h(implode(' · ', $facts)) . '</div>';
        return $out . '</div>';
    }

    /** " (entered by hand)" for marks the panel typed in; empty for RTET marks and older assessments. */
    function rtet_source_note(array $interview): string
    {
        return (($interview['written_test_source'] ?? '') === 'manual' && ($interview['written_test'] ?? '') !== '') ? ' (entered by hand)' : '';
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
