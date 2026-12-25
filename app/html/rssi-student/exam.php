<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('exam');
$s = $SP['student'];
$ctx = $SP['ctx'];
$sid = (string)$s['student_id'];
$can = sp_allowed_pages();

$exams = spd_exams($con, $sid);
$upcoming = spd_upcoming_exams($exams);
$results = spd_results($con, $sid, $ctx['branch']);
// exams grouped by term, newest term first
$terms = [];
foreach ($exams as $e) $terms[$e['exam_type'] . ' ' . $e['academic_year']][] = $e;

sp_header('Exams and results', 'exam');
?>
<style>
    .ex-day { display: flex; gap: 12px; align-items: center; padding: 10px 0; border-top: 1px solid var(--rm-line); }
    .ex-day:first-child { border-top: 0; }
    .ex-date { width: 50px; text-align: center; border-radius: 10px; overflow: hidden; border: 1px solid var(--rm-line); flex: none; }
    .ex-date b { display: block; background: var(--rm-brand); color: #fff; font-size: .66rem; text-transform: uppercase; padding: 1px 0; }
    .ex-date span { display: block; font-weight: 700; font-size: 1.1rem; }
    .ex-res { display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap; padding: 12px 0; border-top: 1px solid var(--rm-line); }
    .ex-res:first-child { border-top: 0; }
</style>
<div class="sp-title mb-3">
    <h1>Exams and results</h1>
    <p>Your exam dates, subjects and marks pattern, and your results once they are published.</p>
</div>

<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Upcoming exams</h5>
                <?php if (!$upcoming): ?>
                    <div class="sp-empty">No exams scheduled right now. Dates appear here when your teacher sets them.</div>
                <?php else: foreach (array_slice($upcoming, 0, 12) as $x): $t = strtotime($x['date']); ?>
                    <div class="ex-day">
                        <div class="ex-date"><b><?php echo date('M', $t); ?></b><span><?php echo date('j', $t); ?></span></div>
                        <div class="flex-grow-1">
                            <div class="fw-semibold"><?php echo sp_e($x['subject']); ?> <span class="sp-pill info"><?php echo sp_e($x['kind']); ?></span></div>
                            <div class="small text-muted"><?php echo sp_e(date('l', $t) . ' · ' . $x['exam'] . ($x['marks'] !== null && $x['marks'] !== '' ? ' · ' . (float)$x['marks'] . ' marks' : '') . ($x['mode'] ? ' · ' . $x['mode'] : '')); ?></div>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <div class="card" id="results">
            <div class="card-body">
                <h5 class="card-title">Results</h5>
                <?php if (!$results): ?>
                    <div class="sp-empty">No results yet.</div>
                <?php else: foreach ($results as $r): ?>
                    <div class="ex-res">
                        <div>
                            <div class="fw-semibold"><?php echo sp_e($r['exam_type'] . ' exam'); ?> <span class="text-muted fw-normal"><?php echo sp_e($r['academic_year']); ?></span></div>
                            <div class="small text-muted"><?php echo (int)$r['subjects']; ?> subject<?php echo (int)$r['subjects'] === 1 ? '' : 's'; ?>
                                <?php if (!$r['published']): ?> · <?php echo $r['publish_date'] ? 'Result on ' . sp_e(sp_date($r['publish_date'], date('H:i', strtotime($r['publish_date'])) === '00:00' ? 'd M Y' : 'd M Y, g:i A')) : 'Result not published yet'; ?><?php endif; ?></div>
                        </div>
                        <?php if ($r['published']): ?>
                            <a class="btn btn-sm btn-primary" href="<?php echo sp_e($r['url']); ?>" target="_blank" rel="noopener"><i class="bi bi-trophy"></i> View result</a>
                        <?php else: ?>
                            <span class="sp-pill">Not out yet</span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; endif; ?>
                <p class="small text-muted mt-2 mb-0">If you have fees due, the result may be held back until they are paid.</p>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">How exams work</h5>
                <table class="table table-sm mb-2">
                    <thead><tr><th>Exam</th><th>Usually in</th><th class="text-end">Max. marks</th></tr></thead>
                    <tbody>
                        <tr><td>First Term</td><td>July</td><td class="text-end">50</td></tr>
                        <tr><td>Half Yearly</td><td>November</td><td class="text-end">50</td></tr>
                        <tr><td>Annual</td><td>March</td><td class="text-end">100</td></tr>
                    </tbody>
                </table>
                <p class="small text-muted mb-0">The written test is descriptive, following your board or school pattern. Your subject teacher sets the question paper. Some subjects also have a viva (oral test).</p>
                <?php if (isset($can['questions'])): ?><a class="btn btn-sm btn-outline-primary mt-3" href="question.php"><i class="bi bi-file-earmark-text"></i> Practise with past question papers</a><?php endif; ?>
            </div>
        </div>

        <?php foreach (array_slice($terms, 0, 3, true) as $term => $list): ?>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title"><?php echo sp_e($term); ?></h5>
                    <div class="table-responsive">
                        <table class="table sp-table mb-0">
                            <thead><tr><th>Subject</th><th>Written</th><th>Viva</th></tr></thead>
                            <tbody>
                                <?php foreach ($list as $e): ?>
                                    <tr>
                                        <td class="fw-semibold"><?php echo sp_e($e['subject']); ?></td>
                                        <td><?php echo $e['exam_date_written'] ? sp_e(sp_date($e['exam_date_written'])) . '<br><small class="text-muted">' . (float)$e['full_marks_written'] . ' marks</small>' : '<span class="text-muted">—</span>'; ?></td>
                                        <td><?php echo $e['exam_date_viva'] ? sp_e(sp_date($e['exam_date_viva'])) . '<br><small class="text-muted">' . (float)$e['full_marks_viva'] . ' marks</small>' : '<span class="text-muted">—</span>'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php
sp_footer();
