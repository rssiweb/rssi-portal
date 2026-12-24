<?php
/**
 * Student attrition – shared by student_attrition.php and export_student_attrition.php
 * so the page and the CSV always show the same students and the same dues.
 *
 * Counts (unchanged from the old page):
 *   enrolled in period  = admitted on/before the end date and not inactive before the start date
 *   new admissions      = admitted between start and end
 *   active at a date    = admitted on/before it and not inactive by then
 *   left                = marked Inactive with effectivefrom between start and end
 *   attrition rate      = left ÷ enrolled,  retention rate = active at end ÷ enrolled
 * "Student ID only" ignores the dates and other filters and looks at just those students.
 *
 * Dues at exit come from the fee ledger (app/util/fee_ledger.php), the same engine as the
 * fee collection page: due = this month's fee − concession − paid + earlier unpaid months.
 * The month is the month of the last attendance (a 1st-of-month punch counts for the month
 * before), or the admission month if they never attended.
 */
require_once __DIR__ . '/fee_ledger.php';

if (!function_exists('sa_filters')) {
    function sa_filters(array $g): array
    {
        $date = fn($v, $d) => (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) ? $v : $d;
        $list = function ($v) {
            $v = array_values(array_filter(array_map('trim', (array)($v ?? [])), fn($x) => $x !== '' && $x !== 'all'));
            return $v;
        };
        $f = [
            'start_date' => $date($g['start_date'] ?? null, date('Y-m-01')),
            'end_date' => $date($g['end_date'] ?? null, date('Y-m-d')),
            'class' => $list($g['class'] ?? []),
            'category' => $list($g['category'] ?? []),
            'student_id' => $list($g['student_id'] ?? []),
            'student_id_only' => !empty($g['student_id_only']),
        ];
        if ($f['start_date'] > $f['end_date']) [$f['start_date'], $f['end_date']] = [$f['end_date'], $f['start_date']];
        return $f;
    }

    /** Extra WHERE parts for the class / category / student filters. Adds to $p. */
    function sa_where(array $f, array &$p): string
    {
        $w = '';
        $add = function ($col, $vals) use (&$p, &$w) {
            if (!$vals) return;
            $p[] = fl_pg_array($vals);
            $w .= " AND s.$col = ANY($" . count($p) . "::text[])";
        };
        if (!$f['student_id_only']) {
            $add('class', $f['class']);
            $add('category', $f['category']);
        }
        $add('student_id', $f['student_id']);
        return $w;
    }

    function sa_count($con, string $sql, array $p): int
    {
        $r = pg_query_params($con, $sql, $p);
        return $r ? (int)pg_fetch_result($r, 0, 0) : 0;
    }

    function sa_duration(?int $days): string
    {
        if ($days === null || $days <= 0) return '';
        if ($days < 30) return $days . ' day' . ($days > 1 ? 's' : '');
        if ($days < 365) {
            $m = intdiv($days, 30); $d = $days % 30;
            return $m . ' month' . ($m > 1 ? 's' : '') . ($d ? ' ' . $d . ' day' . ($d > 1 ? 's' : '') : '');
        }
        $y = intdiv($days, 365); $m = intdiv($days % 365, 30); $d = ($days % 365) % 30;
        $out = [$y . ' year' . ($y > 1 ? 's' : '')];
        if ($m) $out[] = $m . ' month' . ($m > 1 ? 's' : '');
        if ($d) $out[] = $d . ' day' . ($d > 1 ? 's' : '');
        return implode(' ', $out);
    }

    function sa_data($con, array $f): array
    {
        $s = $f['start_date'];
        $e = $f['end_date'];
        $only = $f['student_id_only'];

        // ---- counts
        $p = []; $w = sa_where($f, $p);
        if ($only) {
            $total = sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE TRUE $w", $p);
            $new = 0;
            $atStart = $atEnd = $total;
            $left = sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE s.filterstatus = 'Inactive' $w", $p);
        } else {
            $n = count($p);
            $pp = array_merge($p, [$s, $e]);
            $S = '$' . ($n + 1) . '::date';
            $E = '$' . ($n + 2) . '::date';
            $total = sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE NULLIF(s.doa::text, '')::date <= $E AND (NULLIF(s.effectivefrom::text, '') IS NULL OR NULLIF(s.effectivefrom::text, '')::date >= $S) $w", $pp);
            $new = sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE NULLIF(s.doa::text, '')::date BETWEEN $S AND $E $w", $pp);
            $active = fn($d) => sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE NULLIF(s.doa::text, '')::date <= $" . ($n + 1) . "::date AND (NULLIF(s.effectivefrom::text, '') IS NULL OR NULLIF(s.effectivefrom::text, '')::date > $" . ($n + 1) . "::date) $w", array_merge($p, [$d]));
            $atStart = $active($s);
            $atEnd = $active($e);
            $left = sa_count($con, "SELECT COUNT(*) FROM rssimyprofile_student s WHERE s.filterstatus = 'Inactive' AND NULLIF(s.effectivefrom::text, '')::date BETWEEN $S AND $E $w", $pp);
        }

        // ---- leavers
        $p = []; $w = sa_where($f, $p);
        $period = '';
        if (!$only) {
            $p[] = $s; $p[] = $e;
            $period = " AND NULLIF(s.effectivefrom::text, '')::date BETWEEN \$" . (count($p) - 1) . "::date AND \$" . count($p) . "::date";
        }
        $r = pg_query_params($con, "SELECT s.student_id, s.studentname, s.category, s.class, s.filterstatus, s.doa, s.effectivefrom, s.gender, s.remarks,
                s.type_of_admission, s.contact, MAX(a.punch_in) AS last_attended_date,
                (MAX(a.punch_in)::date - NULLIF(s.doa::text, '')::date) AS total_duration_days
            FROM rssimyprofile_student s
            LEFT JOIN attendance a ON a.user_id = s.student_id
            WHERE s.filterstatus = 'Inactive' $period $w
            GROUP BY s.student_id, s.studentname, s.category, s.class, s.filterstatus, s.doa, s.effectivefrom, s.gender, s.remarks, s.type_of_admission, s.contact
            ORDER BY s.effectivefrom DESC NULLS LAST, s.studentname", $p);
        $students = $r ? (pg_fetch_all($r) ?: []) : [];

        // ---- dues: group by the month fees run up to, then one ledger pass per month
        $groups = [];
        foreach ($students as $i => $st) {
            $base = $st['last_attended_date'] ?: ($st['doa'] ?: date('Y-m-d'));
            $t = strtotime($base);
            if (date('d', $t) === '01') $t = strtotime(date('Y-m-t', strtotime(date('Y-m-01', $t) . ' -1 month')));
            $ym = date('Y-m', $t);
            $students[$i]['due_ym'] = $ym;
            $groups[$ym][] = $st;
        }
        $dues = [];
        foreach ($groups as $ym => $list) {
            [$y, $m] = explode('-', $ym);
            foreach (fl_compute($con, $list, $y, $m) as $row) $dues[$row['student_id']] = $row;
        }

        $gender = ['Male' => 0, 'Female' => 0, 'Binary' => 0];
        $totalDue = 0.0;
        $withDue = 0;
        foreach ($students as $i => $st) {
            if (isset($gender[$st['gender']])) $gender[$st['gender']]++;
            $d = $dues[$st['student_id']] ?? null;
            $students[$i]['due_amount'] = $d ? (float)$d['due_amount'] : 0.0;
            $students[$i]['no_plan'] = $d ? !empty($d['no_active_plan']) : true;
            $students[$i]['fees_due_upto'] = date('F Y', strtotime($students[$i]['due_ym'] . '-01'));
            $students[$i]['class_attended'] = sa_duration($st['total_duration_days'] !== null ? (int)$st['total_duration_days'] : null);
            if ($students[$i]['due_amount'] > 0) { $totalDue += $students[$i]['due_amount']; $withDue++; }
        }

        return [
            'total' => $total, 'new' => $new, 'at_start' => $atStart, 'at_end' => $atEnd, 'left' => $left,
            'attrition' => $total > 0 ? round($left / $total * 100, 2) : 0, 'retention' => $total > 0 ? round($atEnd / $total * 100, 2) : 0,
            'gender' => $gender, 'total_due' => $totalDue, 'with_due' => $withDue, 'students' => $students,
        ];
    }
}
