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

    /**
     * Suggested lines for the teacher's notes, per item: [strength, area to improve, tip for parents].
     * {name} is replaced with the student's first name. Shown on holistic_card_edit.php based on the ratings.
     */
    function hc_item_phrases(): array
    {
        return [
            'health_hygiene' => ['{name} follows good hygiene habits like washing hands and keeping things clean.', '{name} needs regular reminders about hygiene habits such as washing hands.', 'Make hand-washing before meals and after play a daily routine at home.'],
            'gross_motor'    => ['{name} is energetic and shows good balance and coordination in outdoor play.', '{name} needs more practice with running, jumping and balancing activities.', 'Give {name} time to play outdoors every day: running, skipping and ball games.'],
            'fine_motor'     => ['{name} holds the pencil well and enjoys drawing and colouring.', '{name} needs practice with pencil grip, colouring within lines and cutting.', 'Encourage drawing, colouring, clay and simple paper cutting at home.'],
            'fitness'        => ['{name} takes part in physical activities with enthusiasm.', '{name} should be encouraged to take part more actively in physical activities.', 'Plan a short walk or active game with {name} most days.'],
            'discipline'     => ['{name} follows class rules and routines well.', '{name} is learning to follow class rules and routines and needs gentle reminders.', 'Keep simple, regular routines at home for sleep, meals and study.'],
            'cooperation'    => ['{name} works well with others and shares readily.', '{name} is learning to share and take turns during group work.', 'Play board games or team games at home to practise sharing and taking turns.'],
            'empathy'        => ['{name} is kind and caring towards classmates.', '{name} can be helped to notice and respond to the feelings of others.', 'Talk about feelings at home and praise {name} for kind acts.'],
            'confidence'     => ['{name} speaks confidently and is willing to try new things.', '{name} needs encouragement to speak up and try new activities.', 'Let {name} share about the school day and praise the effort, not just the result.'],
            'emotions'       => ['{name} manages emotions well and calms down quickly.', '{name} is learning to manage emotions such as anger or frustration.', 'Help {name} name feelings and practise calming down, like taking deep breaths.'],
            'curiosity'      => ['{name} is curious and asks thoughtful questions.', '{name} can be encouraged to ask more questions and explore.', 'Answer {name}\'s questions patiently and explore things together.'],
            'attention'      => ['{name} listens attentively and stays focused on tasks.', '{name} needs support to stay focused and complete tasks.', 'Keep a quiet, screen-free time each day for reading or homework.'],
            'problem'        => ['{name} thinks through problems and finds solutions.', '{name} needs practice with reasoning and solving simple problems.', 'Play puzzles, counting and sorting games with {name}.'],
            'creativity'     => ['{name} is creative and full of imagination.', '{name} can be encouraged to express ideas creatively.', 'Provide paper, colours and waste material for {name} to create freely.'],
            'communication'  => ['{name} expresses ideas clearly and listens well.', '{name} needs practice speaking in full sentences and listening carefully.', 'Read stories together and ask {name} to retell them in their own words.'],
            'art_craft'      => ['{name} enjoys art and craft and produces neat work.', '{name} can be encouraged to take more interest in art and craft.', 'Do a small art or craft activity with {name} on weekends.'],
            'performing'     => ['{name} enjoys music, dance and drama and performs with confidence.', '{name} can be encouraged to take part in songs, dance and drama.', 'Sing songs and rhymes with {name} and enjoy music together.'],
            'sports'         => ['{name} plays games with enthusiasm and sportsmanship.', '{name} needs encouragement to take part in sports and games.', 'Encourage {name} to play outdoor games with friends.'],
            'honesty'        => ['{name} is honest and takes responsibility for belongings and tasks.', '{name} is learning to take responsibility for belongings and tasks.', 'Give {name} small responsibilities at home, like keeping the school bag ready.'],
            'respect'        => ['{name} is respectful to elders, friends and the environment.', '{name} is learning to be respectful to others and to care for the environment.', 'Model polite words at home and involve {name} in caring for plants or keeping the home clean.'],
        ];
    }

    /** General opening lines for the overall remarks: [rule => line]; rule picks by the average rating */
    function hc_overall_phrases(): array
    {
        return [
            'high' => ['{name} has had an excellent term and is growing well in every area.', '{name} is a confident, happy learner who sets a good example for classmates.'],
            'mid'  => ['{name} has shown steady progress this term.', '{name} is a cheerful learner who participates well in class.'],
            'low'  => ['{name} is settling in and is making progress with support.', '{name} is trying hard and with continued support will grow in confidence.'],
            'any'  => ['{name} comes to school regularly and enjoys learning with friends.', 'With continued encouragement at home and school, {name} will do even better.'],
        ];
    }

    /**
     * Lines this teacher often used in other cards (names replaced with {name}), plus the student's last submitted card.
     * Returns ['history' => [note => [line, ...]], 'last' => ['label' => ..., note => text]]
     */
    function hc_history_suggestions($con, array $card): array
    {
        $out = ['history' => [], 'last' => null];
        $notes = array_keys(hc_long_notes());
        $r = pg_query_params($con, "SELECT hc.overall_remarks, hc.strengths, hc.areas_to_improve, hc.parent_suggestions, s.studentname
            FROM holistic_cards hc LEFT JOIN rssimyprofile_student s ON s.student_id = hc.student_id
            WHERE hc.teacher_id = $1 AND hc.id <> $2 AND hc.student_id <> $3 AND hc.status IN ('Draft', 'Submitted')
            ORDER BY hc.updated_on DESC NULLS LAST LIMIT 200", [$card['teacher_id'], $card['id'], $card['student_id']]);
        $count = [];
        if ($r) while ($row = pg_fetch_assoc($r)) {
            $first = trim(explode(' ', trim((string)$row['studentname']))[0] ?? '');
            foreach ($notes as $k) {
                $text = trim((string)($row[$k] ?? ''));
                if ($text === '') continue;
                foreach (preg_split('/(?<=[.!?।])\s+/u', $text) as $line) {
                    $line = trim(preg_replace('/\s+/u', ' ', $line));
                    if ($first !== '' && mb_strlen($first) > 1) $line = preg_replace('/\b' . preg_quote($first, '/') . '\b/iu', '{name}', $line);
                    $len = mb_strlen($line);
                    if ($len < 15 || $len > 180) continue;
                    // skip lines with he/she/his/her: they may not fit this child
                    if (preg_match('/\b(he|she|his|her|him|hers|himself|herself)\b/i', $line)) continue;
                    // skip lines that still name a specific child (the name of another student was not replaced)
                    if (!str_contains($line, '{name}') && preg_match('/^[A-Z][a-z]+ (is|has|was|can|needs|shows|enjoys|loves)\b/u', $line)) continue;
                    $count[$k][$line] = ($count[$k][$line] ?? 0) + 1;
                }
            }
        }
        foreach ($count as $k => $lines) {
            arsort($lines);   // most used first (ties keep the most recent first)
            $out['history'][$k] = array_slice(array_keys($lines), 0, 6);
        }
        $l = pg_query_params($con, "SELECT exam_type, academic_year, overall_remarks, strengths, areas_to_improve, parent_suggestions
            FROM holistic_cards WHERE student_id = $1 AND id <> $2 AND status = 'Submitted' ORDER BY submitted_on DESC LIMIT 1", [$card['student_id'], $card['id']]);
        if ($l && ($row = pg_fetch_assoc($l))) {
            $out['last'] = ['label' => $row['exam_type'] . ' ' . $row['academic_year']];
            foreach ($notes as $k) $out['last'][$k] = (string)($row[$k] ?? '');
        }
        return $out;
    }

    /** Roles that can see every holistic card (read only unless they are the class teacher) */
    function hc_sees_all(): bool
    {
        global $role, $filterstatus;
        return $filterstatus === 'Active' && in_array($role, ['Admin', 'Offline Manager'], true);
    }

    /** Can the logged-in user open this card? (its class teacher, or Admin / Offline Manager) */
    function hc_can_view(array $card): bool
    {
        global $associatenumber;
        return (string)$card['teacher_id'] === (string)$associatenumber || hc_sees_all();
    }

    /** A friendly "you can't see this" panel instead of a bare error */
    function hc_denied_panel(string $title, string $text, ?string $backUrl = null, string $backLabel = 'Back'): string
    {
        return '<div class="card"><div class="card-body text-center py-5">'
            . '<div class="mx-auto mb-3 d-flex align-items-center justify-content-center" style="width:64px;height:64px;border-radius:18px;background:#fff1f0;color:#c0392b;font-size:30px"><i class="bi bi-shield-lock"></i></div>'
            . '<h5 class="mb-2">' . hc_e($title) . '</h5><p class="text-muted mb-4" style="max-width:520px;margin:0 auto">' . hc_e($text) . '</p>'
            . ($backUrl ? '<a href="' . hc_e($backUrl) . '" class="btn btn-primary"><i class="bi bi-arrow-left"></i> ' . hc_e($backLabel) . '</a>' : '')
            . '</div></div>';
    }

    function hc_status_badge(string $status): string
    {
        $map = ['Assigned' => ['Not started', 'bg-secondary'], 'Draft' => ['Draft', 'bg-warning text-dark'], 'Submitted' => ['Submitted', 'bg-success']];
        [$t, $c] = $map[$status] ?? [$status, 'bg-light text-dark'];
        return '<span class="badge ' . $c . '">' . hc_e($t) . '</span>';
    }
}
