<?php
/**
 * What the student portal shows, read from the same tables the staff portal uses:
 * exams (exams, exam_marks_data, result_publication_dates), library (books, book_orders), attendance,
 * holidays and events, notices, certificates. Every reader copes with a missing table by returning nothing.
 */

function spd_rows($con, string $sql, array $p = []): array
{
    $r = @pg_query_params($con, $sql, $p);
    if (!$r) { error_log('[student portal] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
}

function spd_has($con, string $table): bool
{
    static $c = [];
    if (!isset($c[$table])) {
        $r = @pg_query_params($con, "SELECT to_regclass($1) IS NOT NULL", [$table]);
        $c[$table] = $r && pg_fetch_result($r, 0, 0) === 't';
    }
    return $c[$table];
}

/** "Postgres array or single value" column contains $v (works for int[], text[] and plain columns). */
function spd_in_list_sql(string $col, string $param): string
{
    return "($col IS NULL OR TRIM(BOTH '{}' FROM $col::text) = '' OR $param = ANY(string_to_array(REPLACE(TRIM(BOTH '{}' FROM $col::text), '\"', ''), ',')))";
}

/** The academic year (April–March) a date falls in, as "2026-2027". */
function spd_academic_year(?string $date = null): string
{
    $t = $date ? strtotime($date) : time();
    $y = (int)date('Y', $t);
    return (int)date('n', $t) >= 4 ? "$y-" . ($y + 1) : ($y - 1) . "-$y";
}

/** The student's exams (one row per subject), newest first. */
function spd_exams($con, string $sid): array
{
    if (!spd_has($con, 'exams') || !spd_has($con, 'exam_marks_data')) return [];
    return spd_rows($con, "SELECT e.exam_id, e.exam_type, e.academic_year, e.subject, e.exam_mode, e.full_marks_written, e.full_marks_viva,
                                  e.exam_date_written, e.exam_date_viva
                           FROM exam_marks_data m JOIN exams e ON e.exam_id = m.exam_id
                           WHERE m.student_id = $1
                           ORDER BY COALESCE(e.exam_date_written, e.exam_date_viva) DESC NULLS LAST, e.subject", [$sid]);
}

/** Exam days from today on: [date, subject, kind (Written/Viva), exam]. */
function spd_upcoming_exams(array $exams): array
{
    $out = [];
    $today = date('Y-m-d');
    foreach ($exams as $e) {
        foreach (['written' => 'Written', 'viva' => 'Viva'] as $k => $label) {
            $d = $e['exam_date_' . $k] ? date('Y-m-d', strtotime($e['exam_date_' . $k])) : null;
            if ($d && $d >= $today) $out[] = ['date' => $d, 'subject' => $e['subject'], 'kind' => $label, 'exam' => $e['exam_type'] . ' ' . $e['academic_year'],
                                              'marks' => $k === 'written' ? $e['full_marks_written'] : $e['full_marks_viva'], 'mode' => $e['exam_mode']];
        }
    }
    usort($out, fn($a, $b) => strcmp($a['date'] . $a['subject'], $b['date'] . $b['subject']));
    return $out;
}

/**
 * Results the student can open: an exam the student sat, whose result is published for the student's branch.
 * The result page (get_result.php) still checks the publish date and any fee rule itself.
 */
function spd_results($con, string $sid, string $branch): array
{
    if (!spd_has($con, 'exams') || !spd_has($con, 'exam_marks_data')) return [];
    $pub = spd_has($con, 'result_publication_dates');
    $rows = spd_rows($con, "SELECT e.exam_type, e.academic_year, COUNT(*) AS subjects
                            FROM exam_marks_data m JOIN exams e ON e.exam_id = m.exam_id
                            WHERE m.student_id = $1 GROUP BY e.exam_type, e.academic_year", [$sid]);
    $order = ['First Term' => 1, 'Half Yearly' => 2, 'Annual' => 3];
    $out = [];
    foreach ($rows as $r) {
        $p = $pub ? spd_rows($con, "SELECT publish_date, fee_check_enabled FROM result_publication_dates
                                    WHERE exam_type = $1 AND academic_year = $2 AND (location_id::text = $3 OR location_id IS NULL)
                                    ORDER BY (location_id IS NULL) LIMIT 1", [$r['exam_type'], $r['academic_year'], $branch]) : [];
        $date = $p[0]['publish_date'] ?? null;
        $out[] = $r + [
            'published' => $date && strtotime($date) <= time(),
            'publish_date' => $date,
            'fee_check' => ($p[0]['fee_check_enabled'] ?? 'f') === 't',
            'url' => '../get_result.php?' . http_build_query(['student_id' => $sid, 'exam_type' => $r['exam_type'], 'academic_year' => $r['academic_year']]),
            'sort' => $r['academic_year'] . '-' . ($order[$r['exam_type']] ?? 9),
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['sort'], $a['sort']));
    return $out;
}

/** Library orders of this student, open ones first. */
function spd_books($con, string $sid): array
{
    if (!spd_has($con, 'book_orders')) return [];
    $rows = spd_rows($con, "SELECT o.order_id, o.status, o.order_date, o.issue_date, o.due_date, o.return_date, o.fine_amount, o.fine_settled,
                                   b.book_id, b.title, b.author, b.cover_image
                            FROM book_orders o JOIN books b ON b.book_id = o.book_id
                            WHERE o.user_id = $1
                            ORDER BY CASE o.status WHEN 'issued' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END, o.order_date DESC LIMIT 50", [$sid]);
    $today = date('Y-m-d');
    foreach ($rows as &$r) $r['overdue'] = $r['status'] === 'issued' && $r['due_date'] && substr($r['due_date'], 0, 10) < $today;
    return $rows;
}

/** Days attended: this month, last 30 days, and the last day seen. */
function spd_attendance($con, string $sid): array
{
    $r = spd_rows($con, "SELECT COUNT(DISTINCT punch_in::date) FILTER (WHERE punch_in >= date_trunc('month', CURRENT_DATE)) AS month,
                                COUNT(DISTINCT punch_in::date) FILTER (WHERE punch_in >= CURRENT_DATE - 29) AS last30,
                                MAX(punch_in) AS last_seen
                         FROM attendance WHERE TRIM(user_id::text) = $1", [$sid]);
    return $r[0] ?? ['month' => 0, 'last30' => 0, 'last_seen' => null];
}

/** Holidays and events in the next $days days for the student's branch and class. */
function spd_upcoming($con, string $branch, string $class, int $days = 45): array
{
    $out = [];
    if (spd_has($con, 'holidays')) {
        foreach (spd_rows($con, "SELECT holiday_date AS d, holiday_name AS name FROM holidays
                                 WHERE holiday_date BETWEEN CURRENT_DATE AND CURRENT_DATE + $2::int
                                   AND ($1 = '' OR location IS NULL OR location::text = $1) ORDER BY holiday_date", [$branch, $days]) as $h) {
            $out[] = ['date' => $h['d'], 'title' => $h['name'], 'kind' => 'Holiday', 'time' => '', 'note' => ''];
        }
    }
    if (spd_has($con, 'internal_events')) {
        $types = spd_has($con, 'event_types');
        foreach (spd_rows($con, "SELECT e.event_name, e.event_date, e.is_full_day, e.event_start_time, e.reporting_time, e.description" . ($types ? ", et.display_name AS type_name" : "") . "
                                 FROM internal_events e " . ($types ? "LEFT JOIN event_types et ON et.id = e.event_type" : "") . "
                                 WHERE e.event_date BETWEEN CURRENT_DATE AND CURRENT_DATE + $3::int
                                   AND ($1 = '' OR " . spd_in_list_sql('e.location', '$1') . ")
                                   AND ($2 = '' OR " . spd_in_list_sql('e.applicable_classes', '$2') . ")
                                 ORDER BY e.event_date, e.event_start_time NULLS FIRST", [$branch, $class, $days]) as $e) {
            $t = $e['is_full_day'] === 't' ? 'Full day' : ($e['event_start_time'] ? date('g:i A', strtotime($e['event_start_time'])) : '');
            if ($e['reporting_time']) $t .= ($t ? ' · ' : '') . 'Report by ' . date('g:i A', strtotime($e['reporting_time']));
            $out[] = ['date' => $e['event_date'], 'title' => $e['event_name'], 'kind' => $e['type_name'] ?? 'Event', 'time' => $t,
                      'note' => trim(html_entity_decode(strip_tags((string)$e['description']), ENT_QUOTES, 'UTF-8'))];
        }
    }
    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

/** Public notices, newest first. */
function spd_notices($con, int $n = 5): array
{
    if (!spd_has($con, 'notice')) return [];
    return spd_rows($con, "SELECT noticeid, refnumber, date, subject, noticebody, url FROM notice WHERE category = 'Public' ORDER BY date DESC LIMIT $1", [$n]);
}

/** Certificates and the gems they carry. */
function spd_certificates($con, string $sid): array
{
    if (!spd_has($con, 'certificate')) return [];
    return spd_rows($con, "SELECT * FROM certificate WHERE awarded_to_id = $1 ORDER BY issuedon DESC NULLS LAST", [$sid]);
}

/** Payments recorded for the student (fee_payments), newest first. */
function spd_payments($con, string $sid, int $limit = 100): array
{
    if (!spd_has($con, 'fee_payments')) return [];
    return spd_rows($con, "SELECT p.amount, p.month, p.academic_year, p.collection_date, p.payment_type, p.transaction_id, fc.category_name
                           FROM fee_payments p JOIN fee_categories fc ON fc.id = p.category_id
                           WHERE p.student_id = $1 ORDER BY p.collection_date DESC NULLS LAST, p.academic_year DESC LIMIT $2", [$sid, $limit]);
}
