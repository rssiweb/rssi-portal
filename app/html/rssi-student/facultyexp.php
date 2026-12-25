<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('faculty');
$ctx = $SP['ctx'];
$sid = $SP['student']['student_id'];

// Teaching staff are found by job title (Teacher, Assistant Teacher, Faculty, Centre In-charge...)
const TC_TITLES = '(teacher|faculty|in-?charge|tutor)';
$cols = "m.associatenumber, m.fullname, m.photo, m.eduq, m.mjorsub, m.position, m.basebranch";

/* 1. Teachers who set or took this student's exams in their latest academic year */
$mine = [];
if (spd_has($con, 'exams') && spd_has($con, 'exam_marks_data')) {
    $mine = spd_rows($con, "WITH my AS (
                                SELECT e.* FROM exam_marks_data d JOIN exams e ON e.exam_id = d.exam_id WHERE d.student_id = $1
                            ), ay AS (SELECT MAX(academic_year) AS y FROM my)
                            SELECT $cols, string_agg(DISTINCT my.subject, ', ' ORDER BY my.subject) AS subjects
                            FROM my CROSS JOIN ay
                            CROSS JOIN LATERAL (VALUES (my.teacher_id_written), (my.teacher_id_viva)) t(tid)
                            JOIN rssimyaccount_members m ON m.associatenumber = t.tid AND m.filterstatus = 'Active'
                            WHERE my.academic_year = ay.y
                            GROUP BY $cols
                            ORDER BY m.fullname", [$sid]);
}
$seen = array_column($mine, 'associatenumber');

/* 2. Other teaching staff at the student's centre (or everywhere if the centre is not known) */
$params = [$seen ? '{' . implode(',', array_map(fn($x) => '"' . str_replace('"', '', $x) . '"', $seen)) . '}' : '{}'];
$where = "m.filterstatus = 'Active' AND m.position ~* '" . TC_TITLES . "' AND NOT (m.associatenumber = ANY($1::text[]))";
if ($ctx['branch'] !== null && $ctx['branch'] !== '') {
    $params[] = (string) $ctx['branch'];
    $where .= " AND m.basebranch::text = $2";
}
$centre = spd_rows($con, "SELECT $cols FROM rssimyaccount_members m WHERE $where ORDER BY m.position, m.fullname", $params);

$branches = sp_branches($con);

$card = function ($t) use ($branches) {
    ob_start(); ?>
    <div class="tc">
        <?php echo sp_avatar(['studentname' => $t['fullname'], 'photourl' => $t['photo']], 52); ?>
        <div>
            <b><?php echo sp_e($t['fullname']); ?></b>
            <?php if ($t['position']): ?><small><?php echo sp_e($t['position']); ?></small><?php endif; ?>
            <?php if (!empty($t['subjects'])): ?><small><i class="bi bi-journal-text"></i> Subjects: <?php echo sp_e($t['subjects']); ?></small><?php endif; ?>
            <?php if ($t['mjorsub']): ?><small><i class="bi bi-book"></i> <?php echo sp_e($t['mjorsub']); ?></small><?php endif; ?>
            <?php if ($t['eduq']): ?><small><i class="bi bi-mortarboard"></i> <?php echo sp_e($t['eduq']); ?></small><?php endif; ?>
            <?php $bn = $branches[(string) $t['basebranch']] ?? ''; if ($bn): ?><small><i class="bi bi-geo-alt"></i> <?php echo sp_e($bn); ?></small><?php endif; ?>
        </div>
    </div>
<?php return ob_get_clean();
};

sp_header('My teachers', 'faculty');
?>
<style>
    .tc-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px; }
    .tc { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px; display: flex; gap: 12px; align-items: flex-start; background: #fff; }
    .tc b { display: block; }
    .tc small { display: block; color: var(--rm-sub); }
</style>
<div class="sp-title mb-3">
    <h1>My teachers</h1>
    <p>Who teaches you<?php echo $ctx['branch_name'] ? ' and the teachers at ' . sp_e($ctx['branch_name']) : ''; ?>.</p>
</div>

<?php if ($mine): ?>
    <div class="card">
        <div class="card-body pt-4">
            <h5 class="card-title pt-0">Your teachers <span>· from your exams this year</span></h5>
            <div class="tc-grid"><?php foreach ($mine as $t) echo $card($t); ?></div>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-body pt-4">
        <?php if ($mine || $centre): ?><h5 class="card-title pt-0"><?php echo $ctx['branch_name'] ? 'Teachers at ' . sp_e($ctx['branch_name']) : 'Our teachers'; ?></h5><?php endif; ?>
        <?php if (!$centre): ?>
            <div class="sp-empty"><?php echo $mine ? 'No other teachers to show.' : 'No teachers to show right now.'; ?></div>
        <?php else: ?>
            <div class="tc-grid"><?php foreach ($centre as $t) echo $card($t); ?></div>
        <?php endif; ?>
    </div>
</div>
<?php
sp_footer();
