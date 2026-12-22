<?php
/**
 * Holistic Progress Card (development profile, NEP-style): one card per student per exam,
 * prepared by the assigned class teacher. Separate from the marks report card (print-result.php).
 *
 * Pages:
 *   holistic_assign.php       pick students + exam + class teacher (like exam_create.php)
 *   holistic_cards.php        worklist: teachers see their cards, Admin sees all (and can unlock)
 *   holistic_card_edit.php    the teacher fills one student's card: Save draft / Submit
 *   print-holistic.php        printable card (like print-result.php)
 * Table: holistic_cards (migrations/holistic_card.sql)
 *
 * To change the card's items, edit hc_template() only: the form, checks and print page follow it.
 * Ratings are stored by item key, so renaming a label is safe; removing a key hides old ratings for it.
 */

if (!defined('HC_NOTE_MAX')) {
    define('HC_EXAM_TYPES', ['First Term', 'Half Yearly', 'Annual']);
    define('HC_NOTE_MAX', 300);     // short note per section
    define('HC_LONG_MAX', 2000);    // long notes
}

if (!function_exists('hc_template')) {

    /** Rating scale (stored value => label) */
    function hc_levels(): array
    {
        return [1 => 'Beginner', 2 => 'Progressing', 3 => 'Proficient', 4 => 'Advanced'];
    }

    /** Sections and items of the card */
    function hc_template(): array
    {
        return [
            'physical' => [
                'title' => 'Physical Development',
                'icon'  => 'bi-heart-pulse',
                'items' => [
                    'health_hygiene' => 'Health and hygiene habits',
                    'gross_motor'    => 'Gross motor skills (running, jumping, balance)',
                    'fine_motor'     => 'Fine motor skills (holding a pencil, drawing, cutting)',
                    'fitness'        => 'Fitness and participation in physical activities',
                ],
            ],
            'socio' => [
                'title' => 'Socio-emotional Development and Behaviour',
                'icon'  => 'bi-people',
                'items' => [
                    'discipline'  => 'Discipline and following rules',
                    'cooperation' => 'Cooperation and teamwork',
                    'empathy'     => 'Empathy and kindness towards others',
                    'confidence'  => 'Self-confidence',
                    'emotions'    => 'Managing emotions',
                ],
            ],
            'cognitive' => [
                'title' => 'Cognitive Development and Learning',
                'icon'  => 'bi-lightbulb',
                'items' => [
                    'curiosity'     => 'Curiosity and asking questions',
                    'attention'     => 'Attention and focus',
                    'problem'       => 'Problem solving and reasoning',
                    'creativity'    => 'Creativity and imagination',
                    'communication' => 'Language and communication',
                ],
            ],
            'arts' => [
                'title' => 'Arts, Sports and Values',
                'icon'  => 'bi-palette',
                'items' => [
                    'art_craft'   => 'Art and craft',
                    'performing'  => 'Music, dance and drama',
                    'sports'      => 'Sports and games',
                    'honesty'     => 'Honesty and responsibility',
                    'respect'     => 'Respect for others and the environment',
                ],
            ],
        ];
    }

    /** Long notes: key => [label, required on submit, placeholder] */
    function hc_long_notes(): array
    {
        return [
            'overall_remarks'    => ['Overall teacher remarks', true, "How the child is growing overall this term..."],
            'strengths'          => ['Strengths', true, 'What the child does well, with an example...'],
            'areas_to_improve'   => ['Areas to improve', true, 'What the child can work on next...'],
            'parent_suggestions' => ['Suggestions for parents', false, 'Simple things parents can do at home...'],
        ];
    }

    function hc_e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }

    /** Current academic year (Apr-Mar) and the one before it */
    function hc_academic_years(int $count = 2): array
    {
        $start = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
        $out = [];
        for ($i = 0; $i < $count; $i++) $out[] = ($start - $i) . '-' . ($start - $i + 1);
        return $out;
    }

    /** One card with student details */
    function hc_load($con, int $id): ?array
    {
        $r = pg_query_params($con, "SELECT hc.*, s.studentname, s.dateofbirth, s.photourl, s.category AS student_category,
                t.fullname AS teacher_name, ol.name AS location_name
            FROM holistic_cards hc
            LEFT JOIN rssimyprofile_student s ON s.student_id = hc.student_id
            LEFT JOIN rssimyaccount_members t ON t.associatenumber = hc.teacher_id
            LEFT JOIN office_locations ol ON ol.id::text = hc.location
            WHERE hc.id = $1", [$id]);
        $row = $r ? pg_fetch_assoc($r) : null;
        if (!$row) return null;
        $row['ratings'] = json_decode($row['ratings'] ?? '{}', true) ?: [];
        $row['section_notes'] = json_decode($row['section_notes'] ?? '{}', true) ?: [];
        return $row;
    }

    /** Number of rated items and the total */
    function hc_progress(array $ratings): array
    {
        $total = 0;
        $done = 0;
        foreach (hc_template() as $sec) {
            foreach ($sec['items'] as $k => $_) {
                $total++;
                if (isset(hc_levels()[(int)($ratings[$k] ?? 0)])) $done++;
            }
        }
        return [$done, $total];
    }

    /** Missing items for submitting/locking a card: [] when complete */
    function hc_missing(array $card): array
    {
        $out = [];
        [$done, $total] = hc_progress(is_array($card['ratings']) ? $card['ratings'] : (json_decode($card['ratings'] ?? '{}', true) ?: []));
        if ($done < $total) $out[] = ($total - $done) . ' item(s) not rated';
        foreach (hc_long_notes() as $k => [$label, $required]) {
            if ($required && mb_strlen(trim((string)($card[$k] ?? ''))) < 10) $out[] = $label . ' missing';
        }
        return $out;
    }

    function hc_status_badge(string $status): string
    {
        $map = ['Assigned' => ['Not started', 'bg-secondary'], 'Draft' => ['Draft', 'bg-warning text-dark'], 'Submitted' => ['Submitted', 'bg-success']];
        [$t, $c] = $map[$status] ?? [$status, 'bg-light text-dark'];
        return '<span class="badge ' . $c . '">' . hc_e($t) . '</span>';
    }
}
