<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$exam_type     = trim($_GET['exam_type'] ?? '');
$academic_year = trim($_GET['academic_year'] ?? '');
$location_id   = trim($_GET['location_id'] ?? '');
$format        = trim($_GET['format'] ?? 'detailed');

$valid_exam_types = ['First Term', 'Half Yearly', 'Annual'];
if (!in_array($exam_type, $valid_exam_types, true)) {
    $exam_type = '';
}

// Fetch active locations
$locations_query = "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name";
$locations_result = pg_query($con, $locations_query);
$locations = [];
$location_name = 'All Locations';
if ($locations_result) {
    while ($row = pg_fetch_assoc($locations_result)) {
        $locations[] = $row;
        if ($location_id !== '' && (string)$row['id'] === (string)$location_id) {
            $location_name = $row['name'];
        }
    }
}

$classlist = [
    "Nursery",
    "LKG",
    "UKG",
    "Pre-school",
    "1",
    "2",
    "3",
    "4",
    "5",
    "6",
    "7",
    "8",
    "9",
    "10",
    "11",
    "12",
    "Vocational training"
];
$class_order_map = array_flip($classlist);

// Previous term mapping within the same academic year
$prev_term_map = [
    'Annual'      => 'Half Yearly',
    'Half Yearly' => 'First Term',
    'First Term'  => null
];
$prev_exam_type = $prev_term_map[$exam_type] ?? null;

function addOrdinalSuffixUpper($number)
{
    if (!in_array(($number % 100), [11, 12, 13])) {
        switch ($number % 10) {
            case 1:
                return $number . 'ST';
            case 2:
                return $number . 'ND';
            case 3:
                return $number . 'RD';
        }
    }
    return $number . 'TH';
}

function formatClassGroupLabel(array $classes)
{
    if (count($classes) === 1) {
        $c = $classes[0];
        return is_numeric($c) ? "Class $c" : $c;
    }
    $all_numeric = true;
    foreach ($classes as $c) {
        if (!is_numeric($c)) {
            $all_numeric = false;
            break;
        }
    }
    if ($all_numeric) {
        return 'Class ' . implode('+', $classes);
    }
    return implode('+', $classes);
}

function calculateRanksWithTiesByPercentage(array $students)
{
    if (empty($students)) {
        return [];
    }
    $ranked = [];
    $current_rank = 1;
    $previous_pct = null;
    $skip_count = 0;

    foreach ($students as $student) {
        $current_pct = number_format((float)$student['percentage'], 2, '.', '');
        if ($current_pct === $previous_pct) {
            $student['rank'] = $current_rank;
            $skip_count++;
        } else {
            $current_rank += $skip_count;
            $student['rank'] = $current_rank;
            $skip_count = 1;
        }
        $previous_pct = $current_pct;
        $ranked[] = $student;
    }
    return $ranked;
}

function fetchTermExamRows($con, $academic_year, $exam_type, $location_id)
{
    $sql = "
        SELECT
            s.student_id,
            s.studentname,
            s.gender,
            s.category AS student_category,
            s.caste,
            s.preferredbranch,
            emd.exam_id,
            emd.class,
            emd.category AS exam_category,
            ROUND(emd.written_marks) AS written_marks,
            ROUND(emd.viva_marks) AS viva_marks,
            e.subject,
            e.exam_type,
            e.full_marks_written,
            e.full_marks_viva,
            e.exam_date_written,
            e.exam_date_viva
        FROM exam_marks_data emd
        JOIN exams e ON emd.exam_id = e.exam_id
        JOIN rssimyprofile_student s ON emd.student_id = s.student_id
        WHERE e.academic_year = $1
          AND e.exam_type = $2
    ";
    $params = [$academic_year, $exam_type];
    if ($location_id !== '') {
        $sql .= " AND CAST(s.preferredbranch AS TEXT) = $3";
        $params[] = (string)$location_id;
    }
    $sql .= " ORDER BY emd.class, s.student_id, e.subject";

    $res = pg_query_params($con, $sql, $params);
    $rows = [];
    if ($res) {
        while ($row = pg_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function getGradeForPercentage($percentage, array $grade_rules_list)
{
    $rounded = round($percentage, 2);
    foreach ($grade_rules_list as $rule) {
        $min = (float)$rule['min_percentage'];
        $max = (float)$rule['max_percentage'];
        if ($percentage >= $min && $percentage <= $max) {
            return ['grade' => $rule['grade'], 'description' => $rule['description']];
        }
    }
    foreach ($grade_rules_list as $rule) {
        $min = (float)$rule['min_percentage'];
        $max = (float)$rule['max_percentage'];
        if ($rounded >= $min && $rounded <= $max) {
            return ['grade' => $rule['grade'], 'description' => $rule['description']];
        }
    }
    return ['grade' => 'N/A', 'description' => 'Undefined'];
}

$has_params = ($exam_type !== '' && $academic_year !== '');
$has_data = false;

if ($has_params) {
    $current_rows = fetchTermExamRows($con, $academic_year, $exam_type, $location_id);

    if (!empty($current_rows)) {
        // 1. Determine latest exam date for grade rule lookup
        $written_date = null;
        $viva_date = null;
        foreach ($current_rows as $r) {
            if (!empty($r['exam_date_written']) && $r['exam_date_written'] !== '0000-00-00') {
                if ($written_date === null || $r['exam_date_written'] > $written_date) {
                    $written_date = $r['exam_date_written'];
                }
            }
            if (!empty($r['exam_date_viva']) && $r['exam_date_viva'] !== '0000-00-00') {
                if ($viva_date === null || $r['exam_date_viva'] > $viva_date) {
                    $viva_date = $r['exam_date_viva'];
                }
            }
        }
        $latest_exam_date = max($written_date ?? '', $viva_date ?? '');

        if ($latest_exam_date !== '') {
            $rule_res = pg_query_params(
                $con,
                "SELECT rule_id FROM grade_rules WHERE valid_from <= $1 AND (valid_to IS NULL OR valid_to >= $1) ORDER BY valid_from DESC LIMIT 1",
                [$latest_exam_date]
            );
        } else {
            $rule_res = pg_query($con, "SELECT rule_id FROM grade_rules ORDER BY valid_from DESC LIMIT 1");
        }

        $rule_id = null;
        if ($rule_res && pg_num_rows($rule_res) > 0) {
            $rule_row = pg_fetch_assoc($rule_res);
            $rule_id = $rule_row['rule_id'];
        }

        $grade_rules_list = [];
        $fail_max = 32.99;
        if ($rule_id !== null) {
            $grd_res = pg_query_params(
                $con,
                "SELECT grade, description, min_percentage, max_percentage FROM grade_rule_details WHERE rule_id = $1 ORDER BY min_percentage DESC",
                [$rule_id]
            );
            if ($grd_res) {
                $found_fail = false;
                $max_fail_val = 0;
                while ($gr = pg_fetch_assoc($grd_res)) {
                    $grade_rules_list[] = $gr;
                    if (stripos($gr['description'], 'fail') !== false) {
                        $found_fail = true;
                        if ((float)$gr['max_percentage'] > $max_fail_val) {
                            $max_fail_val = (float)$gr['max_percentage'];
                        }
                    }
                }
                if ($found_fail) {
                    $fail_max = $max_fail_val;
                }
            }
        }

        // 2. Detect grouped classes (exams spanning > 1 distinct class, e.g. Class 4+5+6)
        $exam_classes = [];
        $all_classes_set = [];
        foreach ($current_rows as $r) {
            $cls = trim((string)$r['class']);
            if ($cls === '') continue;
            $all_classes_set[$cls] = true;
            $exam_classes[$r['exam_id']][$cls] = true;
        }

        $uf_parent = [];
        foreach (array_keys($all_classes_set) as $cls) {
            $uf_parent[$cls] = $cls;
        }
        $findRoot = function ($x) use (&$uf_parent, &$findRoot) {
            if ($uf_parent[$x] !== $x) {
                $uf_parent[$x] = $findRoot($uf_parent[$x]);
            }
            return $uf_parent[$x];
        };
        foreach ($exam_classes as $eid => $cls_map) {
            $cls_keys = array_keys($cls_map);
            if (count($cls_keys) > 1) {
                $first_root = $findRoot($cls_keys[0]);
                for ($i = 1; $i < count($cls_keys); $i++) {
                    $r_i = $findRoot($cls_keys[$i]);
                    if ($r_i !== $first_root) {
                        $uf_parent[$r_i] = $first_root;
                    }
                }
            }
        }

        $group_members = [];
        foreach (array_keys($all_classes_set) as $cls) {
            $root = $findRoot($cls);
            $group_members[$root][] = $cls;
        }

        $class_to_group_key = [];
        $groups_meta = [];
        foreach ($group_members as $root => $members) {
            usort($members, function ($a, $b) use ($class_order_map) {
                $ia = $class_order_map[$a] ?? 999;
                $ib = $class_order_map[$b] ?? 999;
                if ($ia === $ib) return strcmp($a, $b);
                return $ia <=> $ib;
            });
            $g_label = formatClassGroupLabel($members);
            $min_order = min(array_map(function ($c) use ($class_order_map) {
                return $class_order_map[$c] ?? 999;
            }, $members));

            $groups_meta[$root] = [
                'key'       => $root,
                'label'     => $g_label,
                'classes'   => $members,
                'sort_rank' => $min_order,
            ];
            foreach ($members as $c) {
                $class_to_group_key[$c] = $root;
            }
        }
        uasort($groups_meta, function ($a, $b) {
            if ($a['sort_rank'] === $b['sort_rank']) {
                return strcmp($a['label'], $b['label']);
            }
            return $a['sort_rank'] <=> $b['sort_rank'];
        });

        // 3. Aggregate marks per student
        $students = [];
        foreach ($current_rows as $r) {
            $sid  = $r['student_id'];
            $cls  = trim((string)$r['class']);
            $gkey = $class_to_group_key[$cls] ?? $cls;
            $subj = trim((string)$r['subject']);
            $full = (float)$r['full_marks_written'] + (float)$r['full_marks_viva'];
            $obt  = (float)$r['written_marks'] + (float)$r['viva_marks'];

            if (!isset($students[$sid])) {
                $g_raw = strtolower(trim((string)($r['gender'] ?? '')));
                $gender = ($g_raw === 'male') ? 'Male' : (($g_raw === 'female') ? 'Female' : 'Other');
                $cat = trim((string)($r['exam_category'] ?: ($r['student_category'] ?: '')));

                $students[$sid] = [
                    'student_id'     => $sid,
                    'studentname'    => $r['studentname'],
                    'gender'         => $gender,
                    'caste'          => $r['caste'] ?: 'Not Declared',
                    'category'       => $cat,
                    'is_lg1'         => (strtoupper($cat) === 'LG1'),
                    'class'          => $cls,
                    'branch'         => (string)($r['preferredbranch'] ?? ''),
                    'group_key'      => $gkey,
                    'total_full'     => 0.0,
                    'total_obtained' => 0.0,
                    'subjects'       => [],
                ];
            }

            if ($full > 0) {
                $students[$sid]['total_full'] += $full;
                $students[$sid]['total_obtained'] += $obt;

                if (!isset($students[$sid]['subjects'][$subj])) {
                    $students[$sid]['subjects'][$subj] = ['obt' => 0.0, 'full' => 0.0];
                }
                $students[$sid]['subjects'][$subj]['obt'] += $obt;
                $students[$sid]['subjects'][$subj]['full'] += $full;
            }
        }

        // EXCLUDE students with 0 total_full OR 0.00% overall percentage
        $students = array_filter($students, function ($s) {
            if ($s['total_full'] <= 0) {
                return false;
            }
            $pct = ($s['total_obtained'] / $s['total_full']) * 100.0;
            return round($pct, 2) > 0.00;
        });

        $has_data = !empty($students);
    }

    if ($has_data) {
        // 4. Class + Subject aggregations strictly from filtered (> 0.00%) students
        $group_subject_stats = [];
        $all_subjects_set = [];
        foreach ($students as $sid => $stu) {
            $gkey = $stu['group_key'];
            foreach ($stu['subjects'] as $subj => $sval) {
                if ($sval['full'] <= 0) continue;
                $all_subjects_set[$subj] = true;
                if (!isset($group_subject_stats[$gkey][$subj])) {
                    $group_subject_stats[$gkey][$subj] = [
                        'obt'      => 0.0,
                        'full'     => 0.0,
                        'students' => []
                    ];
                }
                $group_subject_stats[$gkey][$subj]['obt'] += $sval['obt'];
                $group_subject_stats[$gkey][$subj]['full'] += $sval['full'];
                $group_subject_stats[$gkey][$subj]['students'][$sid] = ($sval['obt'] / $sval['full']) * 100.0;
            }
        }
        $all_subjects_list = array_keys($all_subjects_set);
        sort($all_subjects_list, SORT_NATURAL | SORT_FLAG_CASE);

        // 5. Previous term student percentages (also excluding 0.00%)
        $prev_students = [];
        if ($prev_exam_type !== null) {
            $prev_rows = fetchTermExamRows($con, $academic_year, $prev_exam_type, $location_id);
            foreach ($prev_rows as $r) {
                $sid  = $r['student_id'];
                $full = (float)$r['full_marks_written'] + (float)$r['full_marks_viva'];
                $obt  = (float)$r['written_marks'] + (float)$r['viva_marks'];
                if ($full <= 0) continue;
                if (!isset($prev_students[$sid])) {
                    $prev_students[$sid] = ['total_full' => 0.0, 'total_obtained' => 0.0, 'percentage' => 0.0];
                }
                $prev_students[$sid]['total_full'] += $full;
                $prev_students[$sid]['total_obtained'] += $obt;
            }
            foreach ($prev_students as $sid => &$ps) {
                $ps['percentage'] = ($ps['total_full'] > 0) ? ($ps['total_obtained'] / $ps['total_full']) * 100.0 : 0.0;
            }
            unset($ps);
            $prev_students = array_filter($prev_students, function ($ps) {
                return $ps['total_full'] > 0 && round($ps['percentage'], 2) > 0.00;
            });
        }

        // 6. Overall stats & student-level enrichment
        $total_appeared = count($students);
        $male_appeared = 0;
        $female_appeared = 0;
        $other_appeared = 0;
        $overall_pass = 0;
        $overall_fail = 0;
        $male_pass = 0;
        $male_fail = 0;
        $female_pass = 0;
        $female_fail = 0;
        $distinction_count = 0;
        $sum_percentages = 0.0;

        $grade_distribution = [];
        foreach ($grade_rules_list as $gr) {
            $grade_distribution[$gr['grade']] = 0;
        }

        $overall_both_count = 0;
        $overall_improved_count = 0;
        $at_risk_students = [];
        $improver_candidates = [];

        foreach ($students as $sid => &$stu) {
            $pct = ($stu['total_obtained'] / $stu['total_full']) * 100.0;
            $stu['percentage'] = $pct;
            $sum_percentages += $pct;

            $is_pass = ($pct > $fail_max);
            $stu['passed'] = $is_pass;

            if ($pct >= 75.0) {
                $distinction_count++;
            }

            $g_info = getGradeForPercentage($pct, $grade_rules_list);
            $stu['grade'] = $g_info['grade'];
            $stu['grade_desc'] = $g_info['description'];
            if (!isset($grade_distribution[$g_info['grade']])) {
                $grade_distribution[$g_info['grade']] = 0;
            }
            $grade_distribution[$g_info['grade']]++;

            $is_pass ? $overall_pass++ : $overall_fail++;

            if ($stu['gender'] === 'Male') {
                $male_appeared++;
                $is_pass ? $male_pass++ : $male_fail++;
            } elseif ($stu['gender'] === 'Female') {
                $female_appeared++;
                $is_pass ? $female_pass++ : $female_fail++;
            } else {
                $other_appeared++;
            }

            // Weakest subject
            $weakest_sub = 'N/A';
            $weakest_sub_pct = 101.0;
            foreach ($stu['subjects'] as $sub_name => $sub_val) {
                $sp = ($sub_val['full'] > 0) ? ($sub_val['obt'] / $sub_val['full']) * 100.0 : 0.0;
                if ($sp < $weakest_sub_pct) {
                    $weakest_sub_pct = $sp;
                    $weakest_sub = $sub_name . ' (' . number_format($sp, 1) . '%)';
                }
            }
            $stu['weakest_subject'] = $weakest_sub;

            // Previous term delta
            $stu['prev_percentage'] = null;
            $stu['delta'] = null;
            if (isset($prev_students[$sid])) {
                $prev_pct = $prev_students[$sid]['percentage'];
                $stu['prev_percentage'] = $prev_pct;
                $stu['delta'] = $pct - $prev_pct;
                $overall_both_count++;
                if (round($pct, 2) > round($prev_pct, 2)) {
                    $overall_improved_count++;
                }
                $improver_candidates[] = $stu;
            }

            if (!$is_pass) {
                $at_risk_students[] = $stu;
            }
        }
        unset($stu);

        usort($at_risk_students, fn($a, $b) => $a['percentage'] <=> $b['percentage']);
        usort($improver_candidates, fn($a, $b) => $b['delta'] <=> $a['delta']);

        // Split Section 5 & Section 6 into LG1 (Kalpana Buds School) and Other Categories (RSSI NGO)
        $lg1_improvers = array_slice(
            array_values(array_filter($improver_candidates, fn($s) => $s['is_lg1'] && $s['delta'] > 0)),
            0,
            5
        );
        $rssi_improvers = array_slice(
            array_values(array_filter($improver_candidates, fn($s) => !$s['is_lg1'] && $s['delta'] > 0)),
            0,
            5
        );

        $lg1_at_risk  = array_values(array_filter($at_risk_students, fn($s) => $s['is_lg1']));
        $rssi_at_risk = array_values(array_filter($at_risk_students, fn($s) => !$s['is_lg1']));

        $overall_avg_pct  = ($total_appeared > 0) ? ($sum_percentages / $total_appeared) : 0.0;
        $overall_pass_pct = ($total_appeared > 0) ? ($overall_pass / $total_appeared) * 100.0 : 0.0;
        $male_pass_pct    = ($male_appeared > 0) ? ($male_pass / $male_appeared) * 100.0 : 0.0;
        $female_pass_pct  = ($female_appeared > 0) ? ($female_pass / $female_appeared) * 100.0 : 0.0;

        $prev_appeared_count = count($prev_students);
        $prev_avg_pct = null;
        if ($prev_appeared_count > 0) {
            $prev_sum = 0.0;
            foreach ($prev_students as $ps) {
                $prev_sum += $ps['percentage'];
            }
            $prev_avg_pct = $prev_sum / $prev_appeared_count;
        }

        $appeared_diff = ($prev_exam_type !== null && $prev_appeared_count > 0) ? ($total_appeared - $prev_appeared_count) : null;
        $increase_count = ($appeared_diff !== null && $appeared_diff > 0) ? $appeared_diff : 'N/A';
        $decrease_count = ($appeared_diff !== null && $appeared_diff < 0) ? abs($appeared_diff) : 'N/A';
        if ($appeared_diff === 0) {
            $increase_count = 0;
            $decrease_count = 0;
        }

        // 7. Build class-wise reports + Class-Subject analytics
        $class_reports = [];
        $class_subject_analytics = [];
        $class_subject_chart_map = [];

        foreach ($groups_meta as $gkey => $gmeta) {
            $group_students = array_values(array_filter($students, fn($s) => $s['group_key'] === $gkey));
            if (empty($group_students)) continue;

            usort($group_students, function ($a, $b) {
                $cmp = $b['percentage'] <=> $a['percentage'];
                if ($cmp !== 0) return $cmp;
                return $b['total_obtained'] <=> $a['total_obtained'];
            });

            $ranked_group = calculateRanksWithTiesByPercentage($group_students);

            $g_count = count($ranked_group);
            $g_sum_pct = 0.0;
            $g_pass = 0;
            $g_both = 0;
            $g_improved = 0;
            $g_prev_sum = 0.0;

            foreach ($ranked_group as $gs) {
                $g_sum_pct += $gs['percentage'];
                if ($gs['passed']) $g_pass++;
                if ($gs['prev_percentage'] !== null) {
                    $g_both++;
                    $g_prev_sum += $gs['prev_percentage'];
                    if (round($gs['percentage'], 2) > round($gs['prev_percentage'], 2)) {
                        $g_improved++;
                    }
                }
            }

            $sub_avgs = [];
            $class_sub_rows = [];
            if (!empty($group_subject_stats[$gkey])) {
                foreach ($group_subject_stats[$gkey] as $sname => $sval) {
                    if ($sval['full'] <= 0) continue;
                    $s_avg = ($sval['obt'] / $sval['full']) * 100.0;
                    $sub_avgs[$sname] = $s_avg;
                    $class_subject_chart_map[$gmeta['label']][$sname] = round($s_avg, 2);

                    $s_cnt = count($sval['students']);
                    $s_pass = 0;
                    $s_max = 0.0;
                    foreach ($sval['students'] as $sp) {
                        if ($sp > $fail_max) $s_pass++;
                        if ($sp > $s_max) $s_max = $sp;
                    }
                    $class_sub_rows[] = [
                        'class_label' => $gmeta['label'],
                        'subject'     => $sname,
                        'appeared'    => $s_cnt,
                        'avg_pct'     => $s_avg,
                        'max_pct'     => $s_max,
                        'pass_pct'    => ($s_cnt > 0) ? ($s_pass / $s_cnt) * 100.0 : 0.0,
                    ];
                }
                asort($sub_avgs);
                usort($class_sub_rows, fn($a, $b) => $a['avg_pct'] <=> $b['avg_pct']);
                foreach ($class_sub_rows as $csr) {
                    $class_subject_analytics[] = $csr;
                }
            }

            $focus_areas = [];
            foreach ($sub_avgs as $sname => $spct) {
                if ($spct < 60.0) {
                    $focus_areas[] = $sname . ' (' . number_format($spct, 1) . '%)';
                }
            }
            if (empty($focus_areas) && !empty($sub_avgs)) {
                $lowest = array_slice($sub_avgs, 0, 2, true);
                foreach ($lowest as $sname => $spct) {
                    $focus_areas[] = $sname . ' (' . number_format($spct, 1) . '%)';
                }
            }

            $top3 = array_slice($ranked_group, 0, 3);
            $top_performers = [];
            foreach ($top3 as $tp) {
                $rank_label = ($tp['percentage'] >= 75.0 && $tp['rank'] <= 3)
                    ? addOrdinalSuffixUpper($tp['rank'])
                    : 'X';
                $top_performers[] = [
                    'rank_label' => $rank_label,
                    'student_id' => $tp['student_id'],
                    'name'       => $tp['studentname'],
                    'percentage' => number_format($tp['percentage'], 2) . '%'
                ];
            }

            $class_reports[] = [
                'group_key'       => $gkey,
                'class_label'     => $gmeta['label'],
                'appeared'        => $g_count,
                'avg_pct'         => $g_sum_pct / $g_count,
                'prev_avg_pct'    => ($g_both > 0) ? ($g_prev_sum / $g_both) : null,
                'pass_pct'        => ($g_pass / $g_count) * 100.0,
                'improved_pct'    => ($g_both > 0) ? number_format(($g_improved / $g_both) * 100.0, 2) . '%' : 'N/A',
                'improved_detail' => ($g_both > 0) ? "$g_improved/$g_both" : '',
                'focus_areas'     => !empty($focus_areas) ? implode(', ', array_slice($focus_areas, 0, 3)) : 'ALL',
                'top_performers'  => $top_performers,
            ];
        }
    }
}

// =========================================================================
// Strategy planning – worked out from the results above (no AI). One plan per class:
// who needs support now, who is close to the pass mark, which subjects to re-teach, what is strong,
// targets for the next term and suggested actions. Also used by the Word / PDF document and,
// as anonymous figures only, by the AI suggestions (performance_strategy_api.php).
// =========================================================================
$next_term_label = ['First Term' => 'Half Yearly', 'Half Yearly' => 'Annual', 'Annual' => 'next year\'s First Term'][$exam_type] ?? 'the next term';
$border_band = 10.0;   // "close to the pass mark": passed, but by no more than this many percentage points
$class_plans = [];
$school = ['support' => 0, 'border' => 0, 'weak_subjects' => []];

// Class teachers from the Class Teachers page (class_teachers, migrations/class_teachers.sql), for the date of the exam.
// A class group can have more than one when it spans centres or groups (All centres): all names are listed.
$ct_ready = ($t = @pg_query($con, "SELECT to_regclass('class_teachers') IS NOT NULL")) && pg_fetch_result($t, 0, 0) === 't';
$ct_on = $latest_exam_date ?? '';
if ($ct_on === '' && preg_match('/^(\d{4})/', $academic_year, $ym)) $ct_on = ($ym[1] + 1) . '-03-31';
$ct_cache = [];
$class_teacher_of = function (array $members) use ($con, $ct_ready, $ct_on, &$ct_cache) {
    if (!$ct_ready || $ct_on === '') return '';
    $names = [];
    foreach ($members as [$branch, $class, $cat]) {
        $k = "$branch|$class|$cat";
        if (!array_key_exists($k, $ct_cache)) {
            $r = @pg_query_params($con, "SELECT COALESCE(NULLIF(m.fullname, ''), ct.teacher_id) AS name
                FROM class_teachers ct LEFT JOIN rssimyaccount_members m ON m.associatenumber = ct.teacher_id
                WHERE ct.is_active AND ct.location_id::text = $1::text
                  AND (ct.class = $2 OR ct.class IN (SELECT value FROM school_classes WHERE class_name = $2))
                  AND (ct.category IS NULL OR ct.category = $3)
                  AND ct.valid_from <= $4::date AND (ct.valid_to IS NULL OR ct.valid_to >= $4::date)
                ORDER BY ct.valid_from DESC, (ct.category IS NOT NULL) DESC, ct.id DESC LIMIT 1", [(string)$branch, (string)$class, (string)$cat, $ct_on]);
            $ct_cache[$k] = ($r && pg_num_rows($r)) ? (string)pg_fetch_result($r, 0, 0) : '';
        }
        if ($ct_cache[$k] !== '') $names[$ct_cache[$k]] = true;
    }
    return implode(', ', array_keys($names));
};
if ($has_params && $has_data) {
    foreach ($class_reports as $cr) {
        $gk = $cr['group_key'];
        $gs = array_values(array_filter($students, fn($s) => $s['group_key'] === $gk));
        $combo = [];
        foreach ($gs as $s) $combo[$s['branch'] . '|' . $s['class'] . '|' . $s['category']] = [$s['branch'], $s['class'], $s['category']];
        $teacher = $class_teacher_of(array_values($combo));
        $distinct = count(array_filter($gs, fn($s) => $s['percentage'] >= 75.0));
        $failed = array_values(array_filter($gs, fn($s) => !$s['passed']));
        usort($failed, fn($a, $b) => $a['percentage'] <=> $b['percentage']);
        $border = array_values(array_filter($gs, fn($s) => $s['passed'] && $s['percentage'] <= $fail_max + $border_band));
        usort($border, fn($a, $b) => $a['percentage'] <=> $b['percentage']);

        $subAvg = [];
        foreach ($group_subject_stats[$gk] ?? [] as $sname => $sv) {
            if ($sv['full'] > 0) $subAvg[$sname] = $sv['obt'] / $sv['full'] * 100.0;
        }
        asort($subAvg);
        $weak = array_filter($subAvg, fn($v) => $v < 60.0);
        if (!$weak && $subAvg && reset($subAvg) < 70.0) $weak = array_slice($subAvg, 0, 1, true);
        $weak = array_slice($weak, 0, 3, true);
        $strong = array_filter($subAvg, fn($v) => $v >= 75.0);
        arsort($strong);
        $strong = array_slice($strong, 0, 2, true);
        foreach ($weak as $sname => $v) $school['weak_subjects'][$sname] = ($school['weak_subjects'][$sname] ?? 0) + 1;

        $avg = $cr['avg_pct'];
        $pass = $cr['pass_pct'];
        $status = ($avg >= 75 && $pass >= 95) ? ['Strong', 'ok'] : (($avg >= 60 && $pass >= 80) ? ['Steady', 'info'] : ['Needs attention', $pass < 60 ? 'bad' : 'wait']);
        $impShare = null;
        if ($cr['improved_detail'] !== '') { [$a, $b] = array_map('intval', explode('/', $cr['improved_detail'])); $impShare = $b > 0 ? $a / $b * 100 : null; }

        $pctList = fn($arr) => implode(', ', array_map(fn($k, $v) => $k . ' (' . number_format($v, 1) . '%)', array_keys($arr), $arr));
        $actions = [];
        if ($failed) {
            $lowSubs = [];
            foreach ($failed as $f) { $w = preg_replace('/\s*\(.*$/', '', (string)$f['weakest_subject']); if ($w !== '' && $w !== 'N/A') $lowSubs[$w] = ($lowSubs[$w] ?? 0) + 1; }
            arsort($lowSubs);
            $actions[] = 'Run a small remedial group for the ' . count($failed) . ' student' . (count($failed) === 1 ? '' : 's') . ' below the pass mark, 20–30 minutes a day'
                . ($lowSubs ? ', starting with ' . implode(' and ', array_slice(array_keys($lowSubs), 0, 2)) : '') . '. Re-check them after two weeks.';
        }
        if ($border) $actions[] = 'Give the ' . count($border) . ' student' . (count($border) === 1 ? '' : 's') . ' close to the pass mark a short weekly practice test, so they are not at risk in ' . $next_term_label . '.';
        if ($weak) {
            $w = array_slice($weak, 0, 2, true);
            $names = array_map(fn($k, $v) => $k . ' (' . number_format($v, 1) . '%)', array_keys($w), $w);
            $actions[] = 'Re-teach the basics of ' . implode(' and ', $names) . ' with worksheets and worked examples; give a short class test before ' . $next_term_label . '.';
        }
        if ($impShare !== null && $impShare < 50) $actions[] = 'Only ' . number_format($impShare, 0) . '% of students improved since ' . $prev_exam_type . ' – review the lesson plan and homework routine with the class teacher.';
        if ($cr['top_performers']) $actions[] = 'Ask the top students (' . implode(', ', array_map(fn($t) => $t['name'], array_slice($cr['top_performers'], 0, 3))) . ') to help classmates as peer buddies.';
        if ($status[0] === 'Strong') $actions[] = 'Keep the pace; add enrichment tasks for students already above 75% so they stay challenged.';
        if ($failed || $border) $actions[] = 'Share progress with parents of the students needing support and agree on home practice.';

        $school['support'] += count($failed);
        $school['border'] += count($border);
        $class_plans[] = [
            'class' => $cr['class_label'], 'teacher' => $teacher, 'distinction' => $distinct,
            'distinction_pct' => $cr['appeared'] ? round($distinct / $cr['appeared'] * 100, 1) : 0,
            'status' => $status[0], 'tone' => $status[1],
            'appeared' => $cr['appeared'], 'avg' => round($avg, 2), 'pass' => round($pass, 2),
            'prev' => $cr['prev_avg_pct'] !== null ? round($cr['prev_avg_pct'], 2) : null,
            'improved' => $impShare !== null ? round($impShare, 1) : null,
            'weak' => array_map(fn($v) => round($v, 1), $weak), 'strong' => array_map(fn($v) => round($v, 1), $strong),
            'weak_text' => $weak ? $pctList($weak) : 'None below 60%',
            'failed' => array_map(fn($s) => ['id' => $s['student_id'], 'name' => $s['studentname'], 'pct' => round($s['percentage'], 2), 'low' => $s['weakest_subject']], $failed),
            'border' => array_map(fn($s) => ['id' => $s['student_id'], 'name' => $s['studentname'], 'pct' => round($s['percentage'], 2), 'low' => $s['weakest_subject']], $border),
            'top' => $cr['top_performers'],
            'target_avg' => min(100, (int)ceil($avg + 5)),
            'target_pass' => min(100, (int)ceil(max($pass, $pass + (100 - $pass) / 2))),
            'actions' => $actions,
        ];
    }
    arsort($school['weak_subjects']);
}

// School-level priorities (plain rules)
$priorities = [];
if ($has_params && $has_data) {
    $attn = array_values(array_filter($class_plans, fn($p) => $p['status'] === 'Needs attention'));
    usort($attn, fn($a, $b) => $a['avg'] <=> $b['avg']);
    if ($attn) $priorities[] = 'Classes needing the most attention: ' . implode(', ', array_map(fn($p) => $p['class'] . ' (' . number_format($p['avg'], 1) . '% average, ' . number_format($p['pass'], 0) . '% pass)', array_slice($attn, 0, 3))) . '.';
    if ($school['support']) $priorities[] = $school['support'] . ' student' . ($school['support'] === 1 ? ' is' : 's are') . ' below the pass mark and ' . $school['border'] . ' more ' . ($school['border'] === 1 ? 'is' : 'are') . ' within ' . (int)$border_band . ' points of it – start remedial groups this week.';
    elseif ($school['border']) $priorities[] = 'Everyone passed; ' . $school['border'] . ' student' . ($school['border'] === 1 ? ' is' : 's are') . ' within ' . (int)$border_band . ' points of the pass mark – keep them on regular practice.';
    $common = array_filter($school['weak_subjects'], fn($n) => $n >= 2);
    if ($common) $priorities[] = 'Subjects weak in more than one class: ' . implode(', ', array_map(fn($s, $n) => "$s ($n classes)", array_keys($common), $common)) . ' – plan a common re-teaching approach across teachers.';
    if ($male_appeared > 0 && $female_appeared > 0 && abs($male_pass_pct - $female_pass_pct) >= 10) {
        $lower = $male_pass_pct < $female_pass_pct ? 'boys' : 'girls';
        $priorities[] = 'Pass rate for ' . $lower . ' is ' . number_format(abs($male_pass_pct - $female_pass_pct), 1) . ' points lower – look at attendance and support for this group.';
    }
    if ($prev_avg_pct !== null) {
        $d = $overall_avg_pct - $prev_avg_pct;
        $priorities[] = 'The overall average ' . ($d >= 0 ? 'rose' : 'fell') . ' by ' . number_format(abs($d), 2) . ' points since ' . $prev_exam_type . ($d < 0 ? ' – find out which classes dropped and why.' : '.');
    }
    if (!$priorities) $priorities[] = 'Results are good across classes – keep the current plan and add enrichment for high achievers.';
}

// Divisions for the one-page summary (same bands as the earlier paper report)
$divisions = [];
if ($has_params && $has_data) {
    $bands = [['75% and above', 'Distinction', 75, 101], ['60% – 75%', 'First division', 60, 75], ['50% – 60%', 'Second division', 50, 60],
              [number_format($fail_max + 0.01, 0) . '% – 50%', 'Third division', -1, 50]];
    foreach ($bands as [$range, $name, $lo, $hi]) {
        $n = count(array_filter($students, fn($s) => $s['passed'] && $s['percentage'] < $hi && ($lo < 0 || $s['percentage'] >= $lo)));
        $divisions[] = [$range, $name, $n];
    }
    $divisions[] = ['Below ' . number_format($fail_max + 0.01, 0) . '%', 'Below pass mark', $overall_fail];
}

// Everything the document and the AI need, in one place
$report_json = null;
if ($has_params && $has_data) {
    $report_json = [
        'meta' => [
            'exam' => $exam_type, 'year' => $academic_year, 'location' => $location_name, 'prev' => $prev_exam_type, 'next' => $next_term_label,
            'pass_mark' => round($fail_max, 2), 'border_band' => $border_band, 'generated' => date('j F Y'), 'by' => (string)($fullname ?? ''),
            'ref' => 'PR/' . $academic_year . '/' . strtoupper(implode('', array_map(fn($w) => $w[0], explode(' ', $exam_type)))) . '/' . ($location_id !== '' ? $location_id : 'ALL') . '/' . date('ymd'),
        ],
        'kpi' => [
            'appeared' => $total_appeared, 'appeared_diff' => $appeared_diff, 'pass' => $overall_pass, 'fail' => $overall_fail,
            'pass_pct' => round($overall_pass_pct, 2), 'avg' => round($overall_avg_pct, 2), 'prev_avg' => $prev_avg_pct !== null ? round($prev_avg_pct, 2) : null,
            'improved' => $overall_improved_count, 'compared' => $overall_both_count, 'distinction' => $distinction_count,
        ],
        'gender' => [
            ['Male', $male_appeared, $male_pass, $male_fail, round($male_pass_pct, 1)],
            ['Female', $female_appeared, $female_pass, $female_fail, round($female_pass_pct, 1)],
        ] + ($other_appeared > 0 ? [2 => ['Other', $other_appeared, null, null, null]] : []),
        'grades' => array_map(fn($g, $n) => [$g, $n], array_keys($grade_distribution), array_values($grade_distribution)),
        'grade_rules' => array_map(fn($g) => [$g['grade'], $g['description'], (float)$g['min_percentage'], (float)$g['max_percentage']], $grade_rules_list),
        'classes' => $class_plans,
        'subjects' => array_map(fn($r) => [$r['class_label'], $r['subject'], $r['appeared'], round($r['avg_pct'], 2), round($r['max_pct'], 2), round($r['pass_pct'], 1)], $class_subject_analytics),
        'improvers' => array_map(fn($s) => [$s['student_id'], $s['studentname'], $s['class'], $s['is_lg1'] ? 'Kalpana Buds School' : 'RSSI NGO', round($s['prev_percentage'], 2), round($s['percentage'], 2), round($s['delta'], 2)], array_merge($lg1_improvers, $rssi_improvers)),
        'priorities' => $priorities,
        'summary' => [
            'increase' => $increase_count, 'decrease' => $decrease_count,
            'male' => $male_appeared, 'female' => $female_appeared, 'other' => $other_appeared,
            'male_pass' => $male_pass, 'male_fail' => $male_fail, 'female_pass' => $female_pass, 'female_fail' => $female_fail,
            'divisions' => $divisions,
        ],
    ];
}

?>
<?php
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$n2 = fn($v) => number_format((float)$v, 2);
$student_cell = fn($id, $name) => '<b>' . $h($name) . '</b><div class="rm-meta">' . $h($id) . '</div>';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?php require_once __DIR__ . '/../../util/ui_util.php'; echo ui_css(); ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
    <style>
        .pr-filters { display: grid; grid-template-columns: 170px 150px minmax(160px, 220px) auto 1fr; gap: 10px; align-items: end; padding: 14px 16px; }
        @media (max-width: 991px) { .pr-filters { grid-template-columns: 1fr 1fr; } .pr-filters .pr-dl { grid-column: 1 / -1; justify-self: start !important; } }
        .pr-dl { justify-self: end; }
        .pr-title { display: flex; align-items: baseline; flex-wrap: wrap; gap: 4px 12px; margin: 4px 2px 12px; }
        .pr-title h2 { font-size: 1.15rem; font-weight: 700; margin: 0; }
        .rm .rm-stats.five { grid-template-columns: repeat(5, minmax(0, 1fr)); }
        @media (max-width: 991px) { .rm .rm-stats.five { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .pr-panel { display: none; }
        .pr-panel.on { display: block; }
        .pr-h { font-size: .95rem; font-weight: 700; margin: 0 0 10px; display: flex; align-items: center; gap: 8px; }
        .pr-h .rm-meta { font-weight: 400; }
        .pr-chart { position: relative; height: 270px; }
        .pr-grid2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 991px) { .pr-grid2 { grid-template-columns: 1fr; } }
        .pr-kv { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 12px; font-size: .9rem; }
        .pr-kv > div:nth-child(odd) { color: var(--rm-sub); }
        .pr-kv > div:nth-child(even) { font-weight: 600; text-align: right; }
        .pr-delta { font-size: .78rem; font-weight: 600; }
        .pr-delta.up { color: var(--rm-ok); } .pr-delta.down { color: var(--rm-bad); }
        .pr-plan { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); background: #fff; margin-bottom: 12px; }
        .pr-plan-h { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
        .pr-plan-h h3 { font-size: 1rem; font-weight: 700; margin: 0; }
        .pr-plan-b { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: 16px; padding: 14px 16px; }
        @media (max-width: 991px) { .pr-plan-b { grid-template-columns: 1fr; } }
        .pr-sub { font-size: .74rem; font-weight: 700; color: var(--rm-sub); text-transform: uppercase; letter-spacing: .04em; margin: 10px 0 4px; }
        .pr-sub:first-child { margin-top: 0; }
        .pr-actions { margin: 0; padding-left: 18px; font-size: .9rem; }
        .pr-actions li { margin-bottom: 5px; }
        .pr-names { font-size: .84rem; }
        .pr-names summary { cursor: pointer; color: var(--rm-brand); font-weight: 600; }
        .pr-names ul { margin: 6px 0 0; padding-left: 18px; }
        .pr-target { display: inline-flex; gap: 6px; align-items: center; background: var(--rm-soft); border-radius: 8px; padding: 3px 10px; font-size: .82rem; }
        .pr-ai { border: 1px solid #d6e4fb; background: #f7faff; border-radius: var(--rm-radius); padding: 14px 16px; margin-bottom: 14px; }
        .pr-ai textarea { font-size: .88rem; }
        .pr-ai-out .pr-plan { border-color: #d6e4fb; }
        .pr-ai-tag { font-size: .7rem; font-weight: 700; color: #1a56c4; background: #e8f0fe; border-radius: 6px; padding: 1px 7px; }
        table.ui-t td.c, table.ui-t th.c { text-align: center; }
        .pr-skel { height: 12px; border-radius: 6px; margin: 9px 0; background: linear-gradient(90deg, #eef0f3 25%, #f7f8fa 50%, #eef0f3 75%); background-size: 200% 100%; animation: prsk 1.2s infinite; }
        @keyframes prsk { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
        @media print { .noprint, #header, #sidebar, .back-to-top { display: none !important; } .pr-panel { display: block !important; } #main { margin: 0 !important; padding: 0 !important; } }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <!-- Filters and downloads -->
            <div class="ui-card mb-3 noprint">
                <form method="GET" class="pr-filters">
                    <div><label class="form-label" for="fExam">Examination</label>
                        <select name="exam_type" id="fExam" class="form-select form-select-sm" required>
                            <option value="" disabled <?= $exam_type === '' ? 'selected' : '' ?>>Choose term</option>
                            <?php foreach ($valid_exam_types as $et): ?><option value="<?= $h($et) ?>" <?= $exam_type === $et ? 'selected' : '' ?>><?= $h($et) ?></option><?php endforeach; ?>
                        </select></div>
                    <div><label class="form-label" for="toolbar_academic_year">Academic year</label>
                        <select name="academic_year" id="toolbar_academic_year" class="form-select form-select-sm" required>
                            <option value="" disabled <?= $academic_year === '' ? 'selected' : '' ?>>Choose year</option>
                            <?php if ($academic_year !== ''): ?><option value="<?= $h($academic_year) ?>" selected><?= $h($academic_year) ?></option><?php endif; ?>
                        </select></div>
                    <div><label class="form-label" for="fLoc">Centre</label>
                        <select name="location_id" id="fLoc" class="form-select form-select-sm">
                            <option value="">All centres</option>
                            <?php foreach ($locations as $loc): ?><option value="<?= (int)$loc['id'] ?>" <?= (string)$location_id === (string)$loc['id'] ? 'selected' : '' ?>><?= $h($loc['name']) ?></option><?php endforeach; ?>
                        </select></div>
                    <div><button class="btn btn-primary btn-sm"><i class="bi bi-bar-chart-line"></i> Show report</button></div>
                    <?php if ($has_data): ?>
                        <div class="pr-dl dropdown">
                            <button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown" id="prDlBtn"><i class="bi bi-download"></i> Download report</button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><h6 class="dropdown-header">Detailed report <span class="fw-normal">· several pages</span></h6></li>
                                <li><button type="button" class="dropdown-item" data-dl="docx"><i class="bi bi-file-earmark-word me-2"></i>Word (.docx)</button></li>
                                <li><button type="button" class="dropdown-item" data-dl="pdf"><i class="bi bi-file-earmark-pdf me-2"></i>PDF</button></li>
                                <li class="px-3 pb-1 rm-meta" style="max-width:270px">Summary, class results, subjects, action plan, sign-off and an annexure of students needing support.</li>
                                <li><hr class="dropdown-divider"></li>
                                <li><h6 class="dropdown-header">Summary <span class="fw-normal">· one page</span></h6></li>
                                <li><button type="button" class="dropdown-item" data-dl="sdocx"><i class="bi bi-file-earmark-word me-2"></i>Word (.docx)</button></li>
                                <li><button type="button" class="dropdown-item" data-dl="spdf"><i class="bi bi-file-earmark-pdf me-2"></i>PDF</button></li>
                                <li class="px-3 pb-1 rm-meta" style="max-width:270px">The earlier review format on one page: key figures, divisions, class results with the top 3 and class teachers, and signatures.</li>
                            </ul>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <?php if (!$has_params): ?>
                <div class="ui-card rm-empty"><i class="bi bi-clipboard-data"></i>Choose the examination, the academic year and a centre, then click <b>Show report</b>.</div>
            <?php elseif (!$has_data): ?>
                <div class="ui-card rm-empty"><i class="bi bi-inbox"></i>No marks found for <b><?= $h($exam_type) ?> <?= $h($academic_year) ?></b> at <b><?= $h($location_name) ?></b>.<div class="rm-meta mt-1">Students with 0% are not counted.</div></div>
            <?php else: ?>
                <div class="pr-title">
                    <h2><?= $h($exam_type) ?> Examination <?= $h($academic_year) ?></h2>
                    <span class="rm-meta"><i class="bi bi-geo-alt"></i> <?= $h($location_name) ?> · pass mark above <?= $n2($fail_max) ?>% · students with 0% not counted<?= $prev_exam_type ? ' · compared with ' . $h($prev_exam_type) : '' ?></span>
                </div>

                <div class="rm-stats five">
                    <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Students appeared</div><div class="v"><?= $total_appeared ?></div>
                        <div class="n"><?= $appeared_diff !== null ? ($appeared_diff >= 0 ? '+' : '') . $appeared_diff . ' vs ' . $h($prev_exam_type) : 'First term of the year' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Pass rate</div><div class="v" style="color:var(--rm-ok)"><?= number_format($overall_pass_pct, 1) ?>%</div>
                        <div class="n"><?= $overall_pass ?> passed · <?= $overall_fail ?> below pass mark</div></div>
                    <div class="rm-stat hl"><i class="bi bi-graph-up"></i><div class="k">Average score</div><div class="v"><?= number_format($overall_avg_pct, 1) ?>%</div>
                        <div class="n"><?php if ($prev_avg_pct !== null): $d = $overall_avg_pct - $prev_avg_pct; ?><span class="pr-delta <?= $d >= 0 ? 'up' : 'down' ?>"><?= ($d >= 0 ? '▲ ' : '▼ ') . number_format(abs($d), 1) ?></span> vs <?= $h($prev_exam_type) ?><?php else: ?>Across <?= count($class_reports) ?> class groups<?php endif; ?></div></div>
                    <div class="rm-stat"><i class="bi bi-arrow-up-right-circle"></i><div class="k">Improved</div><div class="v"><?= $overall_both_count ? number_format($overall_improved_count / $overall_both_count * 100, 1) . '%' : '–' ?></div>
                        <div class="n"><?= $overall_both_count ? "$overall_improved_count of $overall_both_count who sat both terms" : 'No earlier term this year' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-award"></i><div class="k">Distinction (75%+)</div><div class="v"><?= $distinction_count ?></div>
                        <div class="n"><?= $total_appeared ? number_format($distinction_count / $total_appeared * 100, 1) : 0 ?>% of students</div></div>
                </div>

                <div class="ui-card">
                    <div class="ui-tabs noprint" role="tablist">
                        <button type="button" class="on" data-tab="overview">Overview</button>
                        <button type="button" data-tab="classes">Classes <span class="cnt"><?= count($class_reports) ?></span></button>
                        <button type="button" data-tab="subjects">Subjects</button>
                        <button type="button" data-tab="students">Students <span class="cnt"><?= count($at_risk_students) ?></span></button>
                        <button type="button" data-tab="plan"><i class="bi bi-lightbulb"></i> Strategy planning</button>
                    </div>
                    <div class="p-3">

                        <!-- Overview -->
                        <div class="pr-panel on" data-panel="overview">
                            <div class="pr-grid2 mb-3">
                                <div class="ui-card p-3">
                                    <div class="pr-h">Summary</div>
                                    <div class="pr-kv">
                                        <div>Students appeared</div><div><?= $total_appeared ?></div>
                                        <?php if ($prev_exam_type): ?><div>Compared with <?= $h($prev_exam_type) ?></div><div><?= $appeared_diff === null ? '–' : ($appeared_diff > 0 ? $appeared_diff . ' more' : ($appeared_diff < 0 ? abs($appeared_diff) . ' fewer' : 'Same number')) ?></div><?php endif; ?>
                                        <div>Passed / below pass mark</div><div><?= $overall_pass ?> / <?= $overall_fail ?></div>
                                        <div>Average score</div><div><?= $n2($overall_avg_pct) ?>%<?= $prev_avg_pct !== null ? ' <span class="rm-meta">(was ' . $n2($prev_avg_pct) . '%)</span>' : '' ?></div>
                                        <div>Distinction (75% and above)</div><div><?= $distinction_count ?></div>
                                        <div>Pass mark</div><div>above <?= $n2($fail_max) ?>%</div>
                                    </div>
                                    <div class="pr-sub mt-3">By gender</div>
                                    <table class="ui-t"><thead><tr><th></th><th class="num">Appeared</th><th class="num">Passed</th><th class="num">Below</th><th class="num">Pass rate</th></tr></thead><tbody>
                                        <tr><td>Boys</td><td class="num"><?= $male_appeared ?></td><td class="num"><?= $male_pass ?></td><td class="num"><?= $male_fail ?></td><td class="num"><?= number_format($male_pass_pct, 1) ?>%</td></tr>
                                        <tr><td>Girls</td><td class="num"><?= $female_appeared ?></td><td class="num"><?= $female_pass ?></td><td class="num"><?= $female_fail ?></td><td class="num"><?= number_format($female_pass_pct, 1) ?>%</td></tr>
                                        <?php if ($other_appeared > 0): ?><tr><td>Other / not recorded</td><td class="num"><?= $other_appeared ?></td><td class="num">–</td><td class="num">–</td><td class="num">–</td></tr><?php endif; ?>
                                    </tbody></table>
                                </div>
                                <div class="ui-card p-3"><div class="pr-h">Class average and pass rate</div><div class="pr-chart"><canvas id="classChart"></canvas></div></div>
                                <div class="ui-card p-3"><div class="pr-h">Grade distribution</div><div class="pr-chart"><canvas id="gradeChart"></canvas></div></div>
                                <div class="ui-card p-3"><div class="pr-h">Pass and below pass mark, by gender</div><div class="pr-chart"><canvas id="genderChart"></canvas></div></div>
                            </div>
                        </div>

                        <!-- Classes -->
                        <div class="pr-panel" data-panel="classes">
                            <div class="table-responsive">
                                <table class="ui-t">
                                    <thead><tr><th>Class</th><th class="num">Appeared</th><th class="num">Average</th><th class="num">Pass rate</th><th class="num">Improved<?= $prev_exam_type ? ' <span class="rm-meta">vs ' . $h($prev_exam_type) . '</span>' : '' ?></th><th>Subjects to focus on</th><th>Top 3</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($class_plans as $i => $p): $cr = $class_reports[$i]; ?>
                                            <tr>
                                                <td><b><?= $h($p['class']) ?></b><div><span class="rm-pill <?= $p['tone'] ?>"><?= $h($p['status']) ?></span></div><?= $p['teacher'] !== '' ? '<div class="rm-meta mt-1"><i class="bi bi-person"></i> ' . $h($p['teacher']) . '</div>' : '' ?></td>
                                                <td class="num"><?= $p['appeared'] ?></td>
                                                <td class="num"><b><?= $n2($p['avg']) ?>%</b><?php if ($p['prev'] !== null): $d = $p['avg'] - $p['prev']; ?><div class="pr-delta <?= $d >= 0 ? 'up' : 'down' ?>"><?= ($d >= 0 ? '▲ ' : '▼ ') . number_format(abs($d), 1) ?></div><?php endif; ?></td>
                                                <td class="num"><?= number_format($p['pass'], 1) ?>%</td>
                                                <td class="num"><?= $cr['improved_pct'] ?><?= $cr['improved_detail'] ? '<div class="rm-meta">' . $h($cr['improved_detail']) . '</div>' : '' ?></td>
                                                <td style="max-width:240px"><?= $p['weak'] ? $h($p['weak_text']) : '<span class="rm-meta">None below 60%</span>' ?></td>
                                                <td style="min-width:200px"><?php foreach ($p['top'] as $t): ?><div class="small"><span class="rm-pill <?= $t['rank_label'] === 'X' ? 'muted' : 'info' ?>" title="<?= $t['rank_label'] === 'X' ? 'Below 75%, so not ranked' : '' ?>"><?= $h($t['rank_label'] === 'X' ? '–' : preg_replace_callback('/(ST|ND|RD|TH)$/', fn($m) => strtolower($m[1]), $t['rank_label'])) ?></span> <?= $h($t['name']) ?> <span class="rm-meta"><?= $h($t['percentage']) ?></span></div><?php endforeach; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="rm-meta mt-2">Ranks are given only to students with 75% or more. Classes taking the same paper are shown together (for example Class 4+5).</div>
                        </div>

                        <!-- Subjects -->
                        <div class="pr-panel" data-panel="subjects">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                <label class="form-label mb-0" for="subjectChartClassFilter">Class</label>
                                <select id="subjectChartClassFilter" class="form-select form-select-sm" style="width:auto">
                                    <option value="__ALL__">All classes</option>
                                    <?php foreach ($class_reports as $cr): ?><option value="<?= $h($cr['class_label']) ?>"><?= $h($cr['class_label']) ?></option><?php endforeach; ?>
                                </select>
                                <span class="rm-meta ms-auto">Below 60% average is marked as a focus area.</span>
                            </div>
                            <div class="ui-card p-3 mb-3"><div class="pr-chart"><canvas id="subjectChart"></canvas></div></div>
                            <div class="table-responsive">
                                <table class="ui-t" id="subjectTable">
                                    <thead><tr><th>Class</th><th>Subject</th><th class="num">Appeared</th><th class="num">Average</th><th class="num">Highest</th><th class="num">Pass rate</th><th>Status</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($class_subject_analytics as $csa): $focus = $csa['avg_pct'] < 60; ?>
                                            <tr data-class="<?= $h($csa['class_label']) ?>">
                                                <td><?= $h($csa['class_label']) ?></td><td><b><?= $h($csa['subject']) ?></b></td><td class="num"><?= $csa['appeared'] ?></td>
                                                <td class="num" style="<?= $focus ? 'color:var(--rm-bad);font-weight:700' : '' ?>"><?= $n2($csa['avg_pct']) ?>%</td>
                                                <td class="num"><?= $n2($csa['max_pct']) ?>%</td><td class="num"><?= number_format($csa['pass_pct'], 1) ?>%</td>
                                                <td><span class="rm-pill <?= $focus ? 'bad' : ($csa['avg_pct'] >= 75 ? 'ok' : 'info') ?>"><?= $focus ? 'Focus area' : ($csa['avg_pct'] >= 75 ? 'Strong' : 'On track') ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Students -->
                        <div class="pr-panel" data-panel="students">
                            <?php
                            $stuTable = function (array $list, string $empty, bool $gain) use ($h, $n2, $student_cell, $prev_exam_type, $exam_type) {
                                if (!$list) { echo '<div class="rm-meta py-2">' . $h($empty) . '</div>'; return; }
                                echo '<table class="ui-t"><thead><tr><th>Student</th><th>Class</th>' . ($gain ? '<th class="num">' . $h($prev_exam_type) . '</th><th class="num">' . $h($exam_type) . '</th><th class="num">Gain</th>' : '<th class="num">Score</th><th>Lowest subject</th>') . '</tr></thead><tbody>';
                                foreach ($list as $s) {
                                    echo '<tr><td>' . $student_cell($s['student_id'], $s['studentname']) . '</td><td>' . $h($s['class']) . (!$s['is_lg1'] && $s['category'] ? ' <span class="rm-meta">' . $h($s['category']) . '</span>' : '') . '</td>'
                                        . ($gain ? '<td class="num">' . $n2($s['prev_percentage']) . '%</td><td class="num">' . $n2($s['percentage']) . '%</td><td class="num" style="color:var(--rm-ok);font-weight:700">+' . $n2($s['delta']) . '</td>'
                                                 : '<td class="num" style="color:var(--rm-bad);font-weight:700">' . $n2($s['percentage']) . '%</td><td>' . $h($s['weakest_subject']) . '</td>') . '</tr>';
                                }
                                echo '</tbody></table>';
                            };
                            ?>
                            <div class="pr-h">Needing remedial support <span class="rm-meta">· below the pass mark</span></div>
                            <div class="pr-grid2 mb-4">
                                <div><div class="pr-sub">Kalpana Buds School (LG1)</div><?php $stuTable($lg1_at_risk, 'No student below the pass mark.', false); ?></div>
                                <div><div class="pr-sub">RSSI NGO</div><?php $stuTable($rssi_at_risk, 'No student below the pass mark.', false); ?></div>
                            </div>
                            <div class="pr-h">Close to the pass mark <span class="rm-meta">· passed by <?= (int)$border_band ?> points or less – keep an eye on them</span></div>
                            <?php $borderAll = []; foreach ($class_plans as $p) foreach ($p['border'] as $b) $borderAll[] = $b + ['class' => $p['class']]; ?>
                            <?php if ($borderAll): ?>
                                <table class="ui-t mb-4"><thead><tr><th>Student</th><th>Class</th><th class="num">Score</th><th>Lowest subject</th></tr></thead><tbody>
                                    <?php foreach ($borderAll as $b): ?><tr><td><?= $student_cell($b['id'], $b['name']) ?></td><td><?= $h($b['class']) ?></td><td class="num" style="color:var(--rm-warn);font-weight:700"><?= $n2($b['pct']) ?>%</td><td><?= $h($b['low']) ?></td></tr><?php endforeach; ?>
                                </tbody></table>
                            <?php else: ?><div class="rm-meta mb-4">No one is just above the pass mark.</div><?php endif; ?>
                            <?php if ($prev_exam_type !== null): ?>
                                <div class="pr-h">Most improved <span class="rm-meta">· since <?= $h($prev_exam_type) ?>, top 5 each</span></div>
                                <div class="pr-grid2">
                                    <div><div class="pr-sub">Kalpana Buds School (LG1)</div><?php $stuTable($lg1_improvers, 'No improvement recorded.', true); ?></div>
                                    <div><div class="pr-sub">RSSI NGO</div><?php $stuTable($rssi_improvers, 'No improvement recorded.', true); ?></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Strategy planning -->
                        <div class="pr-panel" data-panel="plan">
                            <div class="pr-ai noprint" id="prAi">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <div class="pr-h mb-0"><i class="bi bi-stars" style="color:#1a56c4"></i> AI suggestions <span class="rm-meta">· optional</span></div>
                                    <button type="button" class="btn btn-primary btn-sm ms-auto" id="prAiBtn"><i class="bi bi-stars"></i> Get AI suggestions</button>
                                </div>
                                <div class="rm-meta mt-1">Gemini looks at the class figures below (no student names or IDs are sent) and suggests a teaching plan for <?= $h($next_term_label) ?>.</div>
                                <textarea class="form-control mt-2" id="prAiNote" rows="2" maxlength="600" placeholder="Anything it should know? e.g. 6 weeks to the next exam, 2 teachers for Class 4+5, many children miss Saturdays (optional)"></textarea>
                                <div id="prAiOut" class="pr-ai-out mt-3" aria-live="polite"></div>
                            </div>

                            <div class="ui-card p-3 mb-3">
                                <div class="pr-h"><i class="bi bi-flag"></i> Priorities for <?= $h($next_term_label) ?></div>
                                <ul class="pr-actions"><?php foreach ($priorities as $pr): ?><li><?= $h($pr) ?></li><?php endforeach; ?></ul>
                            </div>

                            <?php foreach ($class_plans as $p): ?>
                                <div class="pr-plan">
                                    <div class="pr-plan-h">
                                        <h3><?= $h($p['class']) ?></h3><span class="rm-pill <?= $p['tone'] ?>"><?= $h($p['status']) ?></span><?= $p['teacher'] !== '' ? '<span class="rm-meta"><i class="bi bi-person"></i> ' . $h($p['teacher']) . '</span>' : '' ?>
                                        <span class="rm-meta"><?= $p['appeared'] ?> student<?= $p['appeared'] == 1 ? '' : 's' ?> · average <?= $n2($p['avg']) ?>% · pass <?= number_format($p['pass'], 1) ?>%<?= $p['improved'] !== null ? ' · ' . number_format($p['improved'], 0) . '% improved' : '' ?></span>
                                        <span class="ms-auto d-flex gap-2 flex-wrap"><span class="pr-target"><i class="bi bi-bullseye"></i> Target average <?= $p['target_avg'] ?>%</span><span class="pr-target">Target pass <?= $p['target_pass'] ?>%</span></span>
                                    </div>
                                    <div class="pr-plan-b">
                                        <div>
                                            <div class="pr-sub">Subjects to re-teach</div>
                                            <div><?= $p['weak'] ? implode(' ', array_map(fn($s, $v) => '<span class="rm-pill bad">' . $h($s) . ' ' . number_format($v, 1) . '%</span>', array_keys($p['weak']), $p['weak'])) : '<span class="rm-meta">None below 60%</span>' ?></div>
                                            <?php if ($p['strong']): ?><div class="pr-sub">Strong subjects</div><div><?= implode(' ', array_map(fn($s, $v) => '<span class="rm-pill ok">' . $h($s) . ' ' . number_format($v, 1) . '%</span>', array_keys($p['strong']), $p['strong'])) ?></div><?php endif; ?>
                                            <div class="pr-sub">Students to support</div>
                                            <?php if ($p['failed']): ?>
                                                <details class="pr-names"><summary><?= count($p['failed']) ?> below the pass mark</summary><ul><?php foreach ($p['failed'] as $s): ?><li><?= $h($s['name']) ?> <span class="rm-meta"><?= $h($s['id']) ?> · <?= $n2($s['pct']) ?>% · lowest <?= $h($s['low']) ?></span></li><?php endforeach; ?></ul></details>
                                            <?php else: ?><div class="pr-names rm-meta">Everyone passed.</div><?php endif; ?>
                                            <?php if ($p['border']): ?>
                                                <details class="pr-names mt-1"><summary><?= count($p['border']) ?> close to the pass mark</summary><ul><?php foreach ($p['border'] as $s): ?><li><?= $h($s['name']) ?> <span class="rm-meta"><?= $n2($s['pct']) ?>%</span></li><?php endforeach; ?></ul></details>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <div class="pr-sub">Suggested actions</div>
                                            <ul class="pr-actions"><?php foreach ($p['actions'] as $a): ?><li><?= $h($a) ?></li><?php endforeach; ?></ul>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div class="rm-meta">These suggestions are worked out from the marks. Targets: average +5 points, and half of the gap to a full pass rate.</div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {   // academic years: this one and the four before it
            var now = new Date(), y = now.getMonth() + 1 <= 3 ? now.getFullYear() - 1 : now.getFullYear();
            var sel = document.getElementById('toolbar_academic_year'), chosen = <?= json_encode($academic_year) ?>;
            for (var i = 0; i < 5; i++, y--) { var v = y + '-' + (y + 1); if (v !== chosen) sel.add(new Option(v, v)); }
        })();
    </script>
<?php if ($has_data): ?>
    <script>
        const REPORT = <?= json_encode($report_json, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
        const PR_KEY = 'pr-ai|' + [REPORT.meta.exam, REPORT.meta.year, REPORT.meta.location].join('|');
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        // ---------- tabs
        document.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('on', x === b));
            document.querySelectorAll('[data-panel]').forEach(p => p.classList.toggle('on', p.dataset.panel === b.dataset.tab));
            if (window.prCharts) prCharts.forEach(c => c.resize());
        }));

        // ---------- charts
        Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        Chart.defaults.color = '#64748b';
        const C = { brand: '#3567d6', soft: '#b9c9ee', ok: '#2f855a', bad: '#c53030', grid: '#eef1f5' };
        const classLabels = <?= json_encode(array_column($class_reports, 'class_label')) ?>;
        const legend = { position: 'bottom', labels: { boxWidth: 10, boxHeight: 10, font: { size: 11 } } };
        const yPct = { beginAtZero: true, max: 100, grid: { color: C.grid }, ticks: { callback: v => v + '%' } };
        const classSets = [{ label: <?= json_encode($exam_type) ?> + ' average', data: <?= json_encode(array_map(fn($c) => round($c['avg_pct'], 2), $class_reports)) ?>, backgroundColor: C.brand, borderRadius: 6, maxBarThickness: 34 }];
        <?php if ($prev_exam_type): ?>classSets.push({ label: <?= json_encode($prev_exam_type) ?> + ' average', data: <?= json_encode(array_map(fn($c) => $c['prev_avg_pct'] !== null ? round($c['prev_avg_pct'], 2) : null, $class_reports)) ?>, backgroundColor: C.soft, borderRadius: 6, maxBarThickness: 34 });<?php endif; ?>
        classSets.push({ label: 'Pass rate', data: <?= json_encode(array_map(fn($c) => round($c['pass_pct'], 2), $class_reports)) ?>, type: 'line', borderColor: C.ok, backgroundColor: C.ok, tension: .25, pointRadius: 3 });
        const prCharts = window.prCharts = [];
        prCharts.push(new Chart(document.getElementById('classChart'), { type: 'bar', data: { labels: classLabels, datasets: classSets }, options: { responsive: true, maintainAspectRatio: false, animation: false, scales: { y: yPct, x: { grid: { display: false } } }, plugins: { legend } } }));
        prCharts.push(new Chart(document.getElementById('gradeChart'), { type: 'bar', data: { labels: <?= json_encode(array_keys($grade_distribution)) ?>, datasets: [{ label: 'Students', data: <?= json_encode(array_values($grade_distribution)) ?>, backgroundColor: ['#2f855a', '#38a169', '#3567d6', '#6b8fe0', '#d69e2e', '#dd6b20', '#c53030', '#9b2c2c'], borderRadius: 6, maxBarThickness: 40 }] }, options: { responsive: true, maintainAspectRatio: false, animation: false, scales: { y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: C.grid } }, x: { grid: { display: false } } }, plugins: { legend: { display: false } } } }));
        prCharts.push(new Chart(document.getElementById('genderChart'), { type: 'bar', data: { labels: ['Boys', 'Girls'], datasets: [{ label: 'Passed', data: [<?= $male_pass ?>, <?= $female_pass ?>], backgroundColor: C.ok, borderRadius: 6, maxBarThickness: 46 }, { label: 'Below pass mark', data: [<?= $male_fail ?>, <?= $female_fail ?>], backgroundColor: C.bad, borderRadius: 6, maxBarThickness: 46 }] }, options: { responsive: true, maintainAspectRatio: false, animation: false, scales: { y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: C.grid } }, x: { grid: { display: false } } }, plugins: { legend } } }));
        const allSubjects = <?= json_encode($all_subjects_list) ?>, classSubjectMap = <?= json_encode($class_subject_chart_map ?: new stdClass()) ?>;
        const palette = ['#3567d6', '#2f855a', '#d69e2e', '#805ad5', '#dd6b20', '#319795', '#d53f8c', '#718096'];
        const subjSets = cls => (cls === '__ALL__' ? Object.keys(classSubjectMap) : [cls]).map((c, i) => ({ label: c, data: allSubjects.map(s => classSubjectMap[c] && classSubjectMap[c][s] !== undefined ? classSubjectMap[c][s] : null), backgroundColor: palette[i % palette.length], borderRadius: 4, maxBarThickness: 26 }));
        const subjectChart = new Chart(document.getElementById('subjectChart'), { type: 'bar', data: { labels: allSubjects, datasets: subjSets('__ALL__') }, options: { responsive: true, maintainAspectRatio: false, animation: false, scales: { y: yPct, x: { grid: { display: false }, ticks: { font: { size: 10 } } } }, plugins: { legend } } });
        prCharts.push(subjectChart);
        document.getElementById('subjectChartClassFilter').addEventListener('change', function() {
            subjectChart.data.datasets = subjSets(this.value); subjectChart.update();
            document.querySelectorAll('#subjectTable tbody tr').forEach(tr => { tr.hidden = this.value !== '__ALL__' && tr.dataset.class !== this.value; });
        });

        // ---------- AI suggestions (only when asked)
        let AI = null;
        try { AI = JSON.parse(sessionStorage.getItem(PR_KEY) || 'null'); } catch (e) {}
        const aiOut = document.getElementById('prAiOut'), aiBtn = document.getElementById('prAiBtn');
        function renderAi(a) {
            if (!a) { aiOut.innerHTML = ''; return; }
            const list = l => (l || []).length ? '<ul class="pr-actions">' + l.map(x => '<li>' + esc(x) + '</li>').join('') + '</ul>' : '';
            aiOut.innerHTML =
                (a.summary ? '<p class="mb-2">' + esc(a.summary) + '</p>' : '') +
                ((a.school_priorities || []).length ? '<div class="pr-sub">Priorities</div>' + list(a.school_priorities) : '') +
                (a.classes || []).map(c => '<div class="pr-plan mt-2"><div class="pr-plan-h"><h3>' + esc(c.class) + '</h3><span class="pr-ai-tag">AI</span>' + (c.goal ? '<span class="rm-meta">' + esc(c.goal) + '</span>' : '') + '</div><div class="p-3">' +
                    ((c.actions || []).length ? '<table class="ui-t"><thead><tr><th>What to do</th><th>Who</th><th>When</th></tr></thead><tbody>' + c.actions.map(x => '<tr><td>' + esc(x.action) + '</td><td>' + esc(x.who) + '</td><td>' + esc(x.when) + '</td></tr>').join('') + '</tbody></table>' : '') +
                    (c.check ? '<div class="rm-meta mt-2"><b>How to check progress:</b> ' + esc(c.check) + '</div>' : '') + '</div></div>').join('') +
                (a.parents ? '<div class="pr-sub mt-3">Working with parents</div><p class="mb-1">' + esc(a.parents) + '</p>' : '') +
                ((a.monitoring || []).length ? '<div class="pr-sub mt-2">Monitoring</div>' + list(a.monitoring) : '') +
                '<div class="d-flex flex-wrap align-items-center gap-3 mt-3"><label class="form-check mb-0"><input type="checkbox" class="form-check-input" id="prAiInclude" checked> Include these suggestions in the downloaded report</label>' +
                '<span class="rm-meta ms-auto">Suggested by AI – check before you use them.</span></div>';
            aiBtn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Ask again';
        }
        renderAi(AI);
        aiBtn.addEventListener('click', () => {
            const anon = { meta: { exam: REPORT.meta.exam, year: REPORT.meta.year, prev: REPORT.meta.prev, next: REPORT.meta.next, pass_mark: REPORT.meta.pass_mark }, kpi: REPORT.kpi, gender: REPORT.gender,
                classes: REPORT.classes.map(c => ({ class: c.class, status: c.status, appeared: c.appeared, avg: c.avg, prev: c.prev, pass: c.pass, improved: c.improved, weak: c.weak, strong: c.strong, below_pass: c.failed.length, close_to_pass: c.border.length })) };
            aiBtn.disabled = true; aiBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Thinking…';
            aiOut.innerHTML = '<div class="pr-skel" style="width:60%"></div><div class="pr-skel"></div><div class="pr-skel" style="width:85%"></div><div class="pr-skel" style="width:70%"></div><div class="rm-meta">This can take up to half a minute.</div>';
            fetch('performance_strategy_api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ report: anon, note: document.getElementById('prAiNote').value }) })
                .then(r => r.json())
                .then(j => {
                    if (!j.ok) { aiOut.innerHTML = '<div class="text-danger small">' + esc(j.message || 'No suggestions right now. Please try again.') + '</div>'; renderAiBtn(); return; }
                    AI = j.plan; try { sessionStorage.setItem(PR_KEY, JSON.stringify(AI)); } catch (e) {}
                    renderAi(AI);
                })
                .catch(() => { aiOut.innerHTML = '<div class="text-danger small">Could not reach the AI service. Check the connection and try again.</div>'; renderAiBtn(); })
                .finally(() => { aiBtn.disabled = false; });
        });
        function renderAiBtn() { aiBtn.innerHTML = '<i class="bi bi-stars"></i> Get AI suggestions'; }
    </script>
    <script src="../assets_new/js/performance-report-doc.js?v=1"></script>
<?php endif; ?>
</body>

</html>
