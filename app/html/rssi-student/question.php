<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('questions');
$s = $SP['student'];
$ctx = $SP['ctx'];

$has = spd_has($con, 'question');
$opts = fn($col) => $has ? array_column(spd_rows($con, "SELECT DISTINCT $col AS v FROM question WHERE COALESCE($col::text, '') <> '' ORDER BY 1 DESC"), 'v') : [];
$cats = $opts('category');
sort($cats);
$subjects = $opts('subject');
sort($subjects);
$years = $opts('year');
$examsList = $opts('examname');
$f = [
    'category' => (string)($_GET['category'] ?? (in_array($ctx['category'], $cats, true) ? $ctx['category'] : '')),
    'subject' => (string)($_GET['subject'] ?? ''),
    'year' => (string)($_GET['year'] ?? ''),
    'examname' => (string)($_GET['examname'] ?? ''),
];
$papers = [];
if ($has) {
    $where = [];
    $p = [];
    foreach ($f as $k => $val) if ($val !== '') { $p[] = $val; $where[] = "$k::text = $" . count($p); }
    $papers = spd_rows($con, "SELECT * FROM question" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY year DESC, examname, subject LIMIT 200", $p);
}
$now = time();

sp_header('Question papers', 'questions');
?>
<div class="sp-title mb-3">
    <h1>Question papers</h1>
    <p>Past question papers to practise with. A paper opens once its exam date has passed.</p>
</div>
<div class="card">
    <div class="card-body pt-4">
        <form class="row g-2 mb-3" method="get">
            <?php foreach (['category' => ['Category', $cats], 'subject' => ['Subject', $subjects], 'year' => ['Year', $years], 'examname' => ['Exam', $examsList]] as $k => [$label, $list]): ?>
                <div class="col-6 col-md-3">
                    <select class="form-select" name="<?php echo $k; ?>" onchange="this.form.submit()" aria-label="<?php echo $label; ?>">
                        <option value="">All <?php echo strtolower($label === 'Category' ? 'categories' : ($label === 'Subject' ? 'subjects' : $label . 's')); ?></option>
                        <?php foreach ($list as $o): ?><option <?php echo (string)$o === $f[$k] ? 'selected' : ''; ?>><?php echo sp_e($o); ?></option><?php endforeach; ?>
                    </select>
                </div>
            <?php endforeach; ?>
        </form>
        <?php if (!$papers): ?>
            <div class="sp-empty">No question papers found<?php echo array_filter($f) ? ' for these choices. Try "All".' : '.'; ?></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table sp-table mb-0">
                    <thead><tr><th>Exam</th><th>Subject</th><th>Category</th><th>Test ID</th><th class="text-end">Full marks</th><th>Password</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($papers as $q):
                            $open = empty($q['flag']) || (strtotime((string)$q['flag']) !== false && strtotime((string)$q['flag']) < $now); ?>
                            <tr>
                                <td><?php echo sp_e(trim(($q['examname'] ?? '') . ' ' . ($q['year'] ?? ''))); ?></td>
                                <td class="fw-semibold"><?php echo sp_e($q['subject'] ?? ''); ?></td>
                                <td><?php echo sp_e($q['category'] ?? ''); ?><?php echo !empty($q['class']) ? ' <span class="sp-pill">' . sp_e($q['class']) . '</span>' : ''; ?></td>
                                <td><?php echo sp_e($q['testcode'] ?? ''); ?></td>
                                <td class="text-end"><?php echo sp_e($q['fullmarks'] ?? ''); ?></td>
                                <td><?php echo $open ? sp_e($q['topic'] ?? '') : '<span class="text-muted">—</span>'; ?></td>
                                <td class="text-end">
                                    <?php if ($open && !empty($q['url'])): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?php echo sp_e($q['url']); ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Open</a>
                                    <?php else: ?>
                                        <span class="sp-pill"><?php echo !empty($q['flag']) && strtotime((string)$q['flag']) ? 'Opens ' . sp_e(sp_date($q['flag'])) : 'Not available'; ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
sp_footer();
