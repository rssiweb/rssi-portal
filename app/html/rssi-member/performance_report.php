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
// FORMAT 1: OFFICIAL WORD (.DOC) DOWNLOAD — A4 LANDSCAPE, EXACT LOOK & FEEL
// =========================================================================
if ($format === 'doc' && $has_params && $has_data) {
    $safe_file = preg_replace('/[^A-Za-z0-9_\-]/', '_', "Performance_Review_{$exam_type}_{$academic_year}_{$location_name}");
    header("Content-Type: application/vnd.ms-word; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"{$safe_file}.doc\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    // Embed local logo as base64 if found
    $logo_html = '';
    $logo_candidates = [
        __DIR__ . '/../img/logo.png',
        __DIR__ . '/../img/rssi-logo.png',
        __DIR__ . '/../img/rssi_logo.png',
        __DIR__ . '/../img/logo.jpg',
    ];
    foreach ($logo_candidates as $lp) {
        if (file_exists($lp)) {
            $mime = (strtolower(substr($lp, -4)) === '.jpg') ? 'image/jpeg' : 'image/png';
            $b64 = base64_encode(file_get_contents($lp));
            $logo_html = '<img src="data:' . $mime . ';base64,' . $b64 . '" height="54" />';
            break;
        }
    }
?>
    <html xmlns:o="urn:schemas-microsoft-com:office:office"
        xmlns:w="urn:schemas-microsoft-com:office:word"
        xmlns="http://www.w3.org/TR/REC-html40">

    <head>
        <meta charset="utf-8">
        <title><?= htmlspecialchars("Performance Review: {$exam_type} Examination {$academic_year}") ?></title>
        <!--[if gte mso 9]>
<xml>
<w:WordDocument>
<w:View>Print</w:View>
<w:Zoom>100</w:Zoom>
<w:DoNotOptimizeForBrowser/>
</w:WordDocument>
</xml>
<![endif]-->
        <style>
            @page Section1 {
                size: 29.7cm 21.0cm;
                mso-page-orientation: landscape;
                margin: 0.4in 0.45in 0.5in 0.45in;
                mso-header-margin: 0.2in;
                mso-footer-margin: 0.25in;
                mso-footer: f1;
            }

            div.Section1 {
                page: Section1;
            }

            body {
                font-family: Calibri, "Segoe UI", Arial, sans-serif;
                font-size: 10pt;
                color: #000000;
                margin: 0;
            }

            table {
                border-collapse: collapse;
                width: 100%;
                font-size: 9.5pt;
            }

            th,
            td {
                border: 1px solid #000000;
                padding: 5px 7px;
                vertical-align: middle;
            }

            th {
                background-color: #E7E6E6;
                font-weight: bold;
                text-align: left;
            }

            thead {
                display: table-header-group;
            }

            tr {
                page-break-inside: avoid;
            }

            .header-box {
                border: none;
                width: 100%;
                margin-bottom: 6px;
            }

            .header-box td {
                border: none;
                padding: 2px 4px;
            }

            .logo-strip {
                background-color: #E9ECEF;
                padding: 6px 12px;
                text-align: left;
                margin-bottom: 6px;
            }

            .org-lines {
                text-align: center;
                line-height: 1.3;
                margin-bottom: 10px;
            }

            .doc-title {
                font-size: 12pt;
                font-weight: bold;
                margin: 8px 0 8px 0;
            }

            .sign-table td {
                border: none;
                padding: 8px 4px;
            }

            div.MsoFooter,
            p.MsoFooter {
                margin: 0;
                text-align: right;
                font-size: 9pt;
                color: #595959;
            }
        </style>
    </head>

    <body>
        <div class="Section1">

            <!-- Top Organization Banner & Address (Exact Match) -->
            <?php if ($logo_html !== ''): ?>
                <div class="logo-strip"><?= $logo_html ?></div>
            <?php endif; ?>

            <div class="org-lines">
                <div style="font-size:12.5pt; font-weight:bold;">Rina Shiksha Sahayak Foundation</div>
                <div style="font-size:10pt; font-weight:bold;">(Comprising RSSI NGO and Kalpana Buds School)</div>
                <div style="font-size:9pt;">A Section 8 Non-Profit Organisation under Income Tax Act, Section 12A and 80G Registered</div>
                <div style="font-size:8.5pt;">
                    Reg. office: 1074/801 Jhapetapur, Backside of Municipality, West Medinipur, West Bengal 721301
                    Contact: +91 7980168159 / 9717445551 | Email: info@rssi.in | Website: www.rssi.in
                </div>
            </div>

            <div class="doc-title">
                Performance Review: <?= htmlspecialchars($exam_type) ?> Examination <?= htmlspecialchars($academic_year) ?>
                <?= $location_id !== '' ? ' (' . htmlspecialchars($location_name) . ')' : '' ?>
            </div>

            <!-- Page 1: Summary Table (Exact Structure) -->
            <table border="1" cellspacing="0" cellpadding="5" style="width:100%;">
                <thead>
                    <tr style="mso-header-row:yes;">
                        <th style="width:36%;">Metric</th>
                        <th colspan="4">Count</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Total Number of Students Appeared</td>
                        <td colspan="4"><?= $total_appeared ?></td>
                    </tr>
                    <tr>
                        <td rowspan="2">
                            Comparison with <?= $prev_exam_type ? htmlspecialchars($prev_exam_type . ' Examination ' . $academic_year) : 'Previous Term' ?>
                        </td>
                        <td colspan="2" style="width:32%;">Increase Count</td>
                        <td colspan="2" style="width:32%;"><?= $increase_count ?></td>
                    </tr>
                    <tr>
                        <td colspan="2">Decrease Count</td>
                        <td colspan="2"><?= $decrease_count ?></td>
                    </tr>
                    <tr>
                        <td rowspan="<?= $other_appeared > 0 ? 3 : 2 ?>">Gender Ratio</td>
                        <td colspan="2">Male Students Appeared:</td>
                        <td colspan="2"><?= $male_appeared ?></td>
                    </tr>
                    <tr>
                        <td colspan="2">Female Students Appeared:</td>
                        <td colspan="2"><?= $female_appeared ?></td>
                    </tr>
                    <?php if ($other_appeared > 0): ?>
                        <tr>
                            <td colspan="2">Other Students Appeared:</td>
                            <td colspan="2"><?= $other_appeared ?></td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <td>Overall Pass-Fail</td>
                        <td style="width:16%;">Pass</td>
                        <td style="width:16%;"><?= $overall_pass ?></td>
                        <td style="width:16%;">Fail</td>
                        <td style="width:16%;"><?= $overall_fail ?></td>
                    </tr>
                    <tr>
                        <td>Male Pass-Fail</td>
                        <td>Pass</td>
                        <td><?= $male_pass ?> (<?= number_format($male_pass_pct, 2) ?>%)</td>
                        <td>Fail</td>
                        <td><?= $male_fail ?></td>
                    </tr>
                    <tr>
                        <td>Female Pass-Fail</td>
                        <td>Pass</td>
                        <td><?= $female_pass ?> (<?= number_format($female_pass_pct, 2) ?>%)</td>
                        <td>Fail</td>
                        <td><?= $female_fail ?></td>
                    </tr>
                </tbody>
            </table>

            <!-- Page Break to start Class-wise Table cleanly on Page 2 -->
            <br clear="all" style="mso-special-character:line-break; page-break-before:always" />

            <!-- Class-wise Performance Table (Exact Structure & Repeating Header) -->
            <table border="1" cellspacing="0" cellpadding="4" style="width:100%;">
                <thead>
                    <tr style="mso-header-row:yes;">
                        <th style="width:11%;">Class</th>
                        <th style="width:10%; text-align:center;">Number of Students Appeared</th>
                        <th style="width:10%; text-align:center;">Average Percentage</th>
                        <th style="width:15%; text-align:center;">Improved Students percentage <?= $prev_exam_type ? '(Compared to ' . htmlspecialchars($prev_exam_type) . ')' : '' ?></th>
                        <th style="width:16%;">Subject-Wise Focus Areas</th>
                        <th colspan="3" style="width:38%; text-align:center;">Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($class_reports as $cr):
                        $top_rows = $cr['top_performers'];
                        $rowspan = 1 + max(1, count($top_rows));
                    ?>
                        <tr>
                            <td rowspan="<?= $rowspan ?>"><?= htmlspecialchars($cr['class_label']) ?></td>
                            <td rowspan="<?= $rowspan ?>" style="text-align:center;"><?= $cr['appeared'] ?></td>
                            <td rowspan="<?= $rowspan ?>" style="text-align:center;"><?= number_format($cr['avg_pct'], 2) ?>%</td>
                            <td rowspan="<?= $rowspan ?>" style="text-align:center;"><?= $cr['improved_pct'] ?></td>
                            <td rowspan="<?= $rowspan ?>"><?= htmlspecialchars($cr['focus_areas']) ?></td>
                            <td style="width:7%; text-align:center; font-weight:bold; background-color:#F2F2F2;">Rank</td>
                            <td style="width:21%; font-weight:bold; background-color:#F2F2F2;">Name</td>
                            <td style="width:10%; text-align:center; font-weight:bold; background-color:#F2F2F2;">Percentage obtained</td>
                        </tr>
                        <?php if (!empty($top_rows)): ?>
                            <?php foreach ($top_rows as $tp): ?>
                                <tr>
                                    <td style="text-align:center;"><?= $tp['rank_label'] ?></td>
                                    <td><?= htmlspecialchars($tp['student_id'] . '/ ' . $tp['name']) ?></td>
                                    <td style="text-align:center;"><?= $tp['percentage'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3" style="text-align:center;">N/A</td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <br />

            <!-- Sign-Off Section (Exact Match) -->
            <div style="page-break-inside:avoid;">
                <table border="1" cellspacing="0" cellpadding="4" style="width:100%; margin-bottom:14px;">
                    <thead>
                        <tr style="mso-header-row:yes;">
                            <th style="width:18%;">Class</th>
                            <th style="width:30%;">Class Teacher's Name</th>
                            <th style="width:32%;">Class Teacher's Signature</th>
                            <th style="width:20%;">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($class_reports as $cr): ?>
                            <tr>
                                <td><?= htmlspecialchars($cr['class_label']) ?></td>
                                <td style="height:22px;"></td>
                                <td></td>
                                <td></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <table class="sign-table" style="width:100%; font-size:9.5pt;">
                    <tr>
                        <td style="width:36%; height:28px;"><strong>Centre In-Charge's Name:</strong></td>
                        <td style="width:40%;"><strong>Centre In-Charge's Signature:</strong></td>
                        <td style="width:24%;"><strong>Date:</strong></td>
                    </tr>
                    <tr>
                        <td style="height:28px;"><strong>Director's Name:</strong></td>
                        <td><strong>Director's Signature:</strong></td>
                        <td><strong>Date:</strong></td>
                    </tr>
                    <tr>
                        <td colspan="3" style="height:36px;"><strong>Organization Seal:</strong></td>
                    </tr>
                </table>
            </div>

            <!-- Word Footer with Automatic Page Numbers ("1 | P a g e") -->
            <div style="mso-element:footer" id="f1">
                <p class="MsoFooter">
                    <span style="mso-field-code:' PAGE '">1</span> | P a g e
                </p>
            </div>

        </div>
    </body>

    </html>
<?php
    exit;
}

// =========================================================================
// FORMAT 2: DETAILED ANALYTICS REPORT (NO ORG HEADER BLOCK)
// =========================================================================
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>
        <?= $has_params
            ? htmlspecialchars("Detailed Analytics - {$exam_type} {$academic_year} - {$location_name}")
            : "Term Performance Analytics" ?>
    </title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>

    <style>
        body {
            background-color: #f4f6f9;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
            color: #212529;
            font-size: 13px;
        }

        .toolbar {
            /* position: sticky;
            top: 0;
            z-index: 1030; */
            background: #ffffff;
            border-bottom: 1px solid #dee2e6;
            padding: 10px 20px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
        }

        .report-sheet {
            max-width: 1180px;
            margin: 20px auto;
            background: #ffffff;
            padding: 24px 28px;
            border-radius: 8px;
            box-shadow: 0 2px 12px rgba(0, 0, 0, 0.08);
        }

        .report-title-banner {
            background: #1f4e78;
            color: #ffffff;
            padding: 12px 18px;
            border-radius: 6px;
            margin-bottom: 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .report-title-banner h2 {
            font-size: 18px;
            margin: 0;
            font-weight: 600;
        }

        .kpi-card {
            border: 1px solid #e2e8f0;
            border-left: 4px solid #1f4e78;
            border-radius: 6px;
            padding: 10px 12px;
            background: #f8fafc;
            height: 100%;
        }

        .kpi-value {
            font-size: 20px;
            font-weight: 700;
            color: #1f4e78;
        }

        .kpi-label {
            font-size: 11px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .kpi-sub {
            font-size: 11px;
            color: #475569;
            margin-top: 2px;
        }

        .section-heading {
            font-size: 14px;
            font-weight: 700;
            color: #1f4e78;
            border-left: 4px solid #1f4e78;
            padding-left: 8px;
            margin: 22px 0 10px 0;
        }

        .sub-heading {
            font-size: 12.5px;
            font-weight: 700;
            color: #334155;
            margin: 6px 0;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .table-report th {
            background-color: #eaf1f8 !important;
            color: #1f4e78;
            font-weight: 600;
            vertical-align: middle;
        }

        .table-report td,
        .table-report th {
            border-color: #cbd5e1;
            padding: 6px 8px;
            font-size: 12px;
        }

        .chart-box {
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 12px;
            background: #ffffff;
            height: 290px;
            display: flex;
            flex-direction: column;
        }

        .chart-canvas-wrap {
            position: relative;
            flex: 1;
            min-height: 0;
        }

        .chart-title {
            font-size: 12px;
            font-weight: 600;
            color: #334155;
            margin-bottom: 6px;
        }

        .avoid-break {
            break-inside: avoid;
            page-break-inside: avoid;
        }

        @media print {
            body {
                background: #ffffff;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .noprint {
                display: none !important;
            }

            .report-sheet {
                margin: 0;
                padding: 0;
                box-shadow: none;
                max-width: 100%;
            }
        }
    </style>
</head>

<body>
        <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <!-- Reports -->
                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <br>
    <!-- Top Action Toolbar -->
    <div class="toolbar noprint">
        <div class="container-fluid d-flex flex-wrap justify-content-between align-items-center gap-2">
            <form method="GET" action="" class="d-flex flex-wrap align-items-center gap-2">
                <input type="hidden" name="format" value="detailed">
                <select name="exam_type" class="form-select form-select-sm" style="width:auto;" required>
                    <option value="" disabled <?= empty($exam_type) ? 'selected' : '' ?>>Select Term</option>
                    <?php foreach ($valid_exam_types as $et): ?>
                        <option value="<?= $et ?>" <?= ($exam_type === $et) ? 'selected' : '' ?>><?= $et ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="academic_year" id="toolbar_academic_year" class="form-select form-select-sm" style="width:auto;" required>
                    <option value="" disabled <?= empty($academic_year) ? 'selected' : '' ?>>Select Year</option>
                    <?php if ($academic_year !== ''): ?>
                        <option value="<?= htmlspecialchars($academic_year) ?>" selected><?= htmlspecialchars($academic_year) ?></option>
                    <?php endif; ?>
                </select>
                <select name="location_id" class="form-select form-select-sm" style="width:auto;">
                    <option value="">All Locations</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= (int)$loc['id'] ?>" <?= ((string)$location_id === (string)$loc['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($loc['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-arrow-clockwise"></i> Load Report
                </button>
            </form>

            <?php if ($has_data): ?>
                <div class="d-flex flex-wrap gap-2">
                    <a href="?exam_type=<?= urlencode($exam_type) ?>&academic_year=<?= urlencode($academic_year) ?>&location_id=<?= urlencode($location_id) ?>&format=doc"
                        class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-file-earmark-word"></i> Download Word (.doc)
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div id="reportContent" class="report-sheet">
        <?php if (!$has_params): ?>
            <div class="alert alert-info mb-0">
                Please select an <strong>Exam Term</strong>, <strong>Academic Year</strong>, and <strong>Location</strong> above to generate the report.
            </div>
        <?php elseif (!$has_data): ?>
            <div class="alert alert-warning mb-0">
                No valid exam records (&gt; 0.00%) found for <strong><?= htmlspecialchars($exam_type) ?></strong> (<?= htmlspecialchars($academic_year) ?>)
                at <strong><?= htmlspecialchars($location_name) ?></strong>.
            </div>
        <?php else: ?>
            <!-- Report Title Banner -->
            <div class="report-title-banner">
                <h2>Performance Analytics: <?= htmlspecialchars($exam_type) ?> Examination <?= htmlspecialchars($academic_year) ?></h2>
                <div style="font-size: 12px;">
                    <strong>Location:</strong> <?= htmlspecialchars($location_name) ?> &nbsp;|&nbsp;
                    <strong>Note:</strong> Excludes 0.00% records &nbsp;|&nbsp;
                    <strong>Generated:</strong> <?= date('d M Y') ?>
                </div>
            </div>

            <!-- Analytics KPI Strip -->
            <div class="row g-2 mb-3 avoid-break">
                <div class="col-6 col-md">
                    <div class="kpi-card">
                        <div class="kpi-label">Students Appeared</div>
                        <div class="kpi-value"><?= $total_appeared ?></div>
                        <div class="kpi-sub">
                            <?php if ($appeared_diff !== null): ?>
                                <?= $appeared_diff >= 0 ? "+$appeared_diff" : $appeared_diff ?> vs <?= htmlspecialchars($prev_exam_type) ?>
                            <?php else: ?>
                                First term baseline
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md">
                    <div class="kpi-card" style="border-left-color:#198754;">
                        <div class="kpi-label">Overall Pass Rate</div>
                        <div class="kpi-value text-success"><?= number_format($overall_pass_pct, 2) ?>%</div>
                        <div class="kpi-sub"><?= $overall_pass ?> Pass / <?= $overall_fail ?> Fail</div>
                    </div>
                </div>
                <div class="col-6 col-md">
                    <div class="kpi-card" style="border-left-color:#0d6efd;">
                        <div class="kpi-label">Term Average Score</div>
                        <div class="kpi-value text-primary"><?= number_format($overall_avg_pct, 2) ?>%</div>
                        <div class="kpi-sub">
                            <?php if ($prev_avg_pct !== null):
                                $avg_delta = $overall_avg_pct - $prev_avg_pct; ?>
                                <?= ($avg_delta >= 0 ? '+' : '') . number_format($avg_delta, 2) ?>% vs <?= htmlspecialchars($prev_exam_type) ?>
                            <?php else: ?>
                                Across <?= count($class_reports) ?> class groups
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md">
                    <div class="kpi-card" style="border-left-color:#6f42c1;">
                        <div class="kpi-label">Improved Students</div>
                        <div class="kpi-value" style="color:#6f42c1;">
                            <?= $overall_both_count > 0 ? number_format(($overall_improved_count / $overall_both_count) * 100, 1) . '%' : 'N/A' ?>
                        </div>
                        <div class="kpi-sub">
                            <?= $overall_both_count > 0 ? "$overall_improved_count of $overall_both_count repeat examinees" : "No prior term in year" ?>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md">
                    <div class="kpi-card" style="border-left-color:#fd7e14;">
                        <div class="kpi-label">Distinction (&ge; 75%)</div>
                        <div class="kpi-value" style="color:#fd7e14;"><?= $distinction_count ?></div>
                        <div class="kpi-sub"><?= $total_appeared > 0 ? number_format(($distinction_count / $total_appeared) * 100, 1) : 0 ?>% of appeared</div>
                    </div>
                </div>
            </div>

            <!-- 1. Executive Summary -->
            <div class="section-heading">1. Executive Summary</div>
            <div class="table-responsive avoid-break">
                <table class="table table-bordered table-report">
                    <thead>
                        <tr>
                            <th style="width:32%;">Metric</th>
                            <th colspan="4">Count / Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Total Number of Students Appeared</strong></td>
                            <td colspan="4"><strong><?= $total_appeared ?></strong></td>
                        </tr>
                        <tr>
                            <td rowspan="2" class="align-middle">
                                <strong>Comparison with <?= $prev_exam_type ? htmlspecialchars($prev_exam_type . ' Examination ' . $academic_year) : 'Previous Term' ?></strong>
                            </td>
                            <td colspan="2">Increase Count</td>
                            <td colspan="2"><strong><?= $increase_count ?></strong></td>
                        </tr>
                        <tr>
                            <td colspan="2">Decrease Count</td>
                            <td colspan="2"><strong><?= $decrease_count ?></strong></td>
                        </tr>
                        <tr>
                            <td rowspan="<?= $other_appeared > 0 ? 3 : 2 ?>" class="align-middle"><strong>Gender Ratio</strong></td>
                            <td colspan="2">Male Students Appeared</td>
                            <td colspan="2"><?= $male_appeared ?> (<?= $total_appeared > 0 ? number_format(($male_appeared / $total_appeared) * 100, 1) : 0 ?>%)</td>
                        </tr>
                        <tr>
                            <td colspan="2">Female Students Appeared</td>
                            <td colspan="2"><?= $female_appeared ?> (<?= $total_appeared > 0 ? number_format(($female_appeared / $total_appeared) * 100, 1) : 0 ?>%)</td>
                        </tr>
                        <?php if ($other_appeared > 0): ?>
                            <tr>
                                <td colspan="2">Other Students Appeared</td>
                                <td colspan="2"><?= $other_appeared ?> (<?= number_format(($other_appeared / $total_appeared) * 100, 1) ?>%)</td>
                            </tr>
                        <?php endif; ?>
                        <tr>
                            <td><strong>Overall Pass-Fail</strong> <small class="text-muted">(Pass &gt; <?= number_format($fail_max, 2) ?>%)</small></td>
                            <td>Pass</td>
                            <td><strong><?= $overall_pass ?></strong> (<?= number_format($overall_pass_pct, 2) ?>%)</td>
                            <td>Fail</td>
                            <td><strong><?= $overall_fail ?></strong></td>
                        </tr>
                        <tr>
                            <td><strong>Male Pass-Fail</strong></td>
                            <td>Pass</td>
                            <td><strong><?= $male_pass ?></strong> (<?= number_format($male_pass_pct, 2) ?>%)</td>
                            <td>Fail</td>
                            <td><strong><?= $male_fail ?></strong></td>
                        </tr>
                        <tr>
                            <td><strong>Female Pass-Fail</strong></td>
                            <td>Pass</td>
                            <td><strong><?= $female_pass ?></strong> (<?= number_format($female_pass_pct, 2) ?>%)</td>
                            <td>Fail</td>
                            <td><strong><?= $female_fail ?></strong></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- 2. Visual Analytics -->
            <div class="section-heading">2. Visual Performance Analytics</div>
            <div class="row g-3 mb-3 avoid-break">
                <div class="col-md-6">
                    <div class="chart-box">
                        <div class="chart-title text-center">Class-wise Average % <?= $prev_exam_type ? '(vs ' . htmlspecialchars($prev_exam_type) . ') ' : '' ?>&amp; Pass Rate</div>
                        <div class="chart-canvas-wrap"><canvas id="classChart"></canvas></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="chart-box">
                        <div class="chart-title text-center">Grade Distribution Across Students</div>
                        <div class="chart-canvas-wrap"><canvas id="gradeChart"></canvas></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="chart-box">
                        <div class="chart-title text-center">Gender-wise Pass vs Fail</div>
                        <div class="chart-canvas-wrap"><canvas id="genderChart"></canvas></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="chart-box">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="chart-title mb-0">Subject-wise Average % (Class-wise)</span>
                            <select id="subjectChartClassFilter" class="form-select form-select-sm noprint" style="width:auto; font-size:11px; padding:2px 24px 2px 8px;">
                                <option value="__ALL__">All Classes</option>
                                <?php foreach ($class_reports as $cr): ?>
                                    <option value="<?= htmlspecialchars($cr['class_label']) ?>"><?= htmlspecialchars($cr['class_label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="chart-canvas-wrap"><canvas id="subjectChart"></canvas></div>
                    </div>
                </div>
            </div>

            <!-- 3. Class-wise Breakdown & Top Performers -->
            <div class="section-heading">3. Class-wise Breakdown &amp; Top Performers</div>
            <div class="table-responsive">
                <table class="table table-bordered table-report align-middle">
                    <thead>
                        <tr>
                            <th rowspan="2">Class</th>
                            <th rowspan="2">Students Appeared</th>
                            <th rowspan="2">Average Percentage</th>
                            <th rowspan="2">Improved Students % <?= $prev_exam_type ? '(vs ' . htmlspecialchars($prev_exam_type) . ')' : '' ?></th>
                            <th rowspan="2">Subject-Wise Focus Areas</th>
                            <th colspan="3" class="text-center">Details (Top 3)</th>
                        </tr>
                        <tr>
                            <th>Rank</th>
                            <th>Name</th>
                            <th>Percentage Obtained</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($class_reports as $cr):
                            $top_rows = $cr['top_performers'];
                            $rowspan = max(1, count($top_rows));
                        ?>
                            <tr class="avoid-break">
                                <td rowspan="<?= $rowspan ?>"><strong><?= htmlspecialchars($cr['class_label']) ?></strong></td>
                                <td rowspan="<?= $rowspan ?>" class="text-center"><?= $cr['appeared'] ?></td>
                                <td rowspan="<?= $rowspan ?>" class="text-center">
                                    <strong><?= number_format($cr['avg_pct'], 2) ?>%</strong>
                                    <br><small class="text-muted">Pass: <?= number_format($cr['pass_pct'], 1) ?>%</small>
                                </td>
                                <td rowspan="<?= $rowspan ?>" class="text-center">
                                    <strong><?= $cr['improved_pct'] ?></strong>
                                    <?php if ($cr['improved_detail'] !== ''): ?>
                                        <br><small class="text-muted">(<?= $cr['improved_detail'] ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td rowspan="<?= $rowspan ?>"><?= htmlspecialchars($cr['focus_areas']) ?></td>
                                <?php if (!empty($top_rows)): ?>
                                    <td class="text-center"><strong><?= $top_rows[0]['rank_label'] ?></strong></td>
                                    <td><?= htmlspecialchars($top_rows[0]['student_id'] . ' / ' . $top_rows[0]['name']) ?></td>
                                    <td class="text-end"><?= $top_rows[0]['percentage'] ?></td>
                                <?php else: ?>
                                    <td colspan="3" class="text-center text-muted">N/A</td>
                                <?php endif; ?>
                            </tr>
                            <?php for ($i = 1; $i < count($top_rows); $i++): ?>
                                <tr>
                                    <td class="text-center"><strong><?= $top_rows[$i]['rank_label'] ?></strong></td>
                                    <td><?= htmlspecialchars($top_rows[$i]['student_id'] . ' / ' . $top_rows[$i]['name']) ?></td>
                                    <td class="text-end"><?= $top_rows[$i]['percentage'] ?></td>
                                </tr>
                            <?php endfor; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- 4. Subject-wise Performance Insights (Class-wise Breakdown) -->
            <div class="section-heading">4. Subject-wise Performance Insights (Class-wise Breakdown)</div>
            <div class="table-responsive">
                <table class="table table-bordered table-report">
                    <thead>
                        <tr>
                            <th>Class</th>
                            <th>Subject</th>
                            <th class="text-center">Appeared</th>
                            <th class="text-center">Avg %</th>
                            <th class="text-center">Highest %</th>
                            <th class="text-center">Pass %</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $prev_cls = null;
                        foreach ($class_subject_analytics as $csa):
                            $is_focus = ($csa['avg_pct'] < 60.0);
                        ?>
                            <tr>
                                <td><strong><?= ($prev_cls !== $csa['class_label']) ? htmlspecialchars($csa['class_label']) : '' ?></strong></td>
                                <td><?= htmlspecialchars($csa['subject']) ?></td>
                                <td class="text-center"><?= $csa['appeared'] ?></td>
                                <td class="text-center <?= $is_focus ? 'text-danger fw-bold' : '' ?>"><?= number_format($csa['avg_pct'], 2) ?>%</td>
                                <td class="text-center"><?= number_format($csa['max_pct'], 2) ?>%</td>
                                <td class="text-center"><?= number_format($csa['pass_pct'], 1) ?>%</td>
                                <td class="text-center">
                                    <?php if ($is_focus): ?>
                                        <span class="badge bg-danger">Focus Area</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">On Track</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php
                            $prev_cls = $csa['class_label'];
                        endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- 5. Top Improved Students (Split: Kalpana Buds School vs RSSI NGO) -->
            <?php if ($prev_exam_type !== null): ?>
                <div class="section-heading">5. Top Improved Students (vs <?= htmlspecialchars($prev_exam_type) ?>)</div>
                <div class="row g-3 avoid-break">
                    <!-- Table 5A: Kalpana Buds School (LG1) -->
                    <div class="col-md-6">
                        <div class="sub-heading">
                            <span class="badge bg-primary">Kalpana Buds School (LG1)</span>
                        </div>
                        <?php if (empty($lg1_improvers)): ?>
                            <div class="alert alert-light border py-2 mb-0">No improved students recorded for Kalpana Buds School (LG1).</div>
                        <?php else: ?>
                            <table class="table table-bordered table-report mb-0">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Class</th>
                                        <th class="text-center"><?= htmlspecialchars($prev_exam_type) ?></th>
                                        <th class="text-center"><?= htmlspecialchars($exam_type) ?></th>
                                        <th class="text-center">Gain</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lg1_improvers as $ti): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($ti['student_id'] . ' / ' . $ti['studentname']) ?></td>
                                            <td><?= htmlspecialchars($ti['class']) ?></td>
                                            <td class="text-center"><?= number_format($ti['prev_percentage'], 2) ?>%</td>
                                            <td class="text-center"><?= number_format($ti['percentage'], 2) ?>%</td>
                                            <td class="text-center text-success fw-bold">+<?= number_format($ti['delta'], 2) ?>%</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>

                    <!-- Table 5B: RSSI NGO (Other Categories) -->
                    <div class="col-md-6">
                        <div class="sub-heading">
                            <span class="badge bg-info text-dark">RSSI NGO (Other Categories)</span>
                        </div>
                        <?php if (empty($rssi_improvers)): ?>
                            <div class="alert alert-light border py-2 mb-0">No improved students recorded for RSSI NGO.</div>
                        <?php else: ?>
                            <table class="table table-bordered table-report mb-0">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Class (Cat.)</th>
                                        <th class="text-center"><?= htmlspecialchars($prev_exam_type) ?></th>
                                        <th class="text-center"><?= htmlspecialchars($exam_type) ?></th>
                                        <th class="text-center">Gain</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rssi_improvers as $ti): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($ti['student_id'] . ' / ' . $ti['studentname']) ?></td>
                                            <td><?= htmlspecialchars($ti['class'] . ($ti['category'] !== '' ? ' (' . $ti['category'] . ')' : '')) ?></td>
                                            <td class="text-center"><?= number_format($ti['prev_percentage'], 2) ?>%</td>
                                            <td class="text-center"><?= number_format($ti['percentage'], 2) ?>%</td>
                                            <td class="text-center text-success fw-bold">+<?= number_format($ti['delta'], 2) ?>%</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 6. Students Requiring Remedial Attention (Split: Kalpana Buds School vs RSSI NGO) -->
            <div class="section-heading"><?= ($prev_exam_type !== null) ? '6.' : '5.' ?> Students Requiring Remedial Attention (Failed)</div>
            <div class="row g-3 avoid-break">
                <!-- Table 6A: Kalpana Buds School (LG1) -->
                <div class="col-md-6">
                    <div class="sub-heading">
                        <span class="badge bg-primary">Kalpana Buds School (LG1)</span>
                    </div>
                    <?php if (empty($lg1_at_risk)): ?>
                        <div class="alert alert-success py-2 mb-0">All appeared students in Kalpana Buds School (LG1) passed.</div>
                    <?php else: ?>
                        <table class="table table-bordered table-report mb-0">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Class</th>
                                    <th class="text-center">Score %</th>
                                    <th>Lowest Subject</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lg1_at_risk as $ar): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($ar['student_id'] . ' / ' . $ar['studentname']) ?></td>
                                        <td><?= htmlspecialchars($ar['class']) ?></td>
                                        <td class="text-center text-danger fw-bold"><?= number_format($ar['percentage'], 2) ?>%</td>
                                        <td><?= htmlspecialchars($ar['weakest_subject']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <!-- Table 6B: RSSI NGO (Other Categories) -->
                <div class="col-md-6">
                    <div class="sub-heading">
                        <span class="badge bg-info text-dark">RSSI NGO (Other Categories)</span>
                    </div>
                    <?php if (empty($rssi_at_risk)): ?>
                        <div class="alert alert-success py-2 mb-0">All appeared students in RSSI NGO passed.</div>
                    <?php else: ?>
                        <table class="table table-bordered table-report mb-0">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Class (Cat.)</th>
                                    <th class="text-center">Score %</th>
                                    <th>Lowest Subject</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rssi_at_risk as $ar): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($ar['student_id'] . ' / ' . $ar['studentname']) ?></td>
                                        <td><?= htmlspecialchars($ar['class'] . ($ar['category'] !== '' ? ' (' . $ar['category'] . ')' : '')) ?></td>
                                        <td class="text-center text-danger fw-bold"><?= number_format($ar['percentage'], 2) ?>%</td>
                                        <td><?= htmlspecialchars($ar['weakest_subject']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
                    </div>
                </div><!-- End Reports -->
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
      <script src="../assets_new/js/main.js"></script>
  
    <script>
        (function() {
            var now = new Date();
            var m = now.getMonth() + 1;
            var currentYear = (m <= 3) ? now.getFullYear() - 1 : now.getFullYear();
            var selectedYear = <?= json_encode($academic_year) ?>;
            var sel = document.getElementById('toolbar_academic_year');
            for (var i = 0; i < 5; i++) {
                var year = currentYear + '-' + (currentYear + 1);
                if (year !== selectedYear) {
                    sel.add(new Option(year, year));
                }
                currentYear--;
            }
        })();
    </script>

    <?php if ($has_data): ?>
        <script>
            Chart.defaults.animation = false;

            const classLabels = <?= json_encode(array_column($class_reports, 'class_label')) ?>;
            const classAvg = <?= json_encode(array_map(fn($c) => round($c['avg_pct'], 2), $class_reports)) ?>;
            const classPrevAvg = <?= json_encode(array_map(fn($c) => $c['prev_avg_pct'] !== null ? round($c['prev_avg_pct'], 2) : null, $class_reports)) ?>;
            const classPass = <?= json_encode(array_map(fn($c) => round($c['pass_pct'], 2), $class_reports)) ?>;
            const hasPrev = <?= json_encode($prev_exam_type !== null) ?>;

            const classDatasets = [{
                    label: '<?= htmlspecialchars($exam_type) ?> Avg %',
                    data: classAvg,
                    backgroundColor: 'rgba(31, 78, 120, 0.85)',
                    borderRadius: 4
                },
                {
                    label: 'Pass Rate %',
                    data: classPass,
                    type: 'line',
                    borderColor: '#198754',
                    backgroundColor: '#198754',
                    tension: 0.25
                }
            ];
            if (hasPrev) {
                classDatasets.splice(1, 0, {
                    label: '<?= htmlspecialchars((string)$prev_exam_type) ?> Avg %',
                    data: classPrevAvg,
                    backgroundColor: 'rgba(148, 163, 184, 0.7)',
                    borderRadius: 4
                });
            }

            new Chart(document.getElementById('classChart'), {
                type: 'bar',
                data: {
                    labels: classLabels,
                    datasets: classDatasets
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                boxWidth: 12,
                                font: {
                                    size: 11
                                }
                            }
                        }
                    }
                }
            });

            new Chart(document.getElementById('gradeChart'), {
                type: 'bar',
                data: {
                    labels: <?= json_encode(array_keys($grade_distribution)) ?>,
                    datasets: [{
                        label: 'Students',
                        data: <?= json_encode(array_values($grade_distribution)) ?>,
                        backgroundColor: ['#0d6efd', '#198754', '#20c997', '#ffc107', '#fd7e14', '#dc3545'],
                        borderRadius: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                stepSize: 1
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: false
                        }
                    }
                }
            });

            new Chart(document.getElementById('genderChart'), {
                type: 'bar',
                data: {
                    labels: ['Male', 'Female'],
                    datasets: [{
                            label: 'Pass',
                            data: [<?= $male_pass ?>, <?= $female_pass ?>],
                            backgroundColor: '#198754',
                            borderRadius: 4
                        },
                        {
                            label: 'Fail',
                            data: [<?= $male_fail ?>, <?= $female_fail ?>],
                            backgroundColor: '#dc3545',
                            borderRadius: 4
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                stepSize: 1
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                boxWidth: 12,
                                font: {
                                    size: 11
                                }
                            }
                        }
                    }
                }
            });

            // Class-wise Subject Average Chart with Class Filter
            const allSubjects = <?= json_encode($all_subjects_list) ?>;
            const classSubjectMap = <?= json_encode($class_subject_chart_map) ?>;
            const palette = ['#1f4e78', '#0d6efd', '#198754', '#fd7e14', '#6f42c1', '#20c997', '#d63384', '#6c757d'];

            function buildSubjectDatasets(selectedClass) {
                const classesToShow = (selectedClass === '__ALL__') ?
                    Object.keys(classSubjectMap) : [selectedClass];

                return classesToShow.map((cls, idx) => ({
                    label: cls,
                    data: allSubjects.map(subj => (classSubjectMap[cls] && classSubjectMap[cls][subj] !== undefined) ? classSubjectMap[cls][subj] : null),
                    backgroundColor: palette[idx % palette.length],
                    borderRadius: 3
                }));
            }

            const subjectChart = new Chart(document.getElementById('subjectChart'), {
                type: 'bar',
                data: {
                    labels: allSubjects,
                    datasets: buildSubjectDatasets('__ALL__')
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100
                        },
                        x: {
                            ticks: {
                                font: {
                                    size: 10
                                }
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                boxWidth: 10,
                                font: {
                                    size: 10
                                }
                            }
                        }
                    }
                }
            });

            document.getElementById('subjectChartClassFilter').addEventListener('change', function() {
                subjectChart.data.datasets = buildSubjectDatasets(this.value);
                subjectChart.update();
            });
        </script>
    <?php endif; ?>
</body>

</html>