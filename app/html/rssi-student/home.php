<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('home');
$s = $SP['student'];
$ctx = $SP['ctx'];
$sid = (string)$s['student_id'];
$can = sp_allowed_pages();

$fee = isset($can['fees']) || isset($can['payment']) ? sp_fees($con, $s) : null;
$due = $fee && empty($fee['no_active_plan']) ? (float)$fee['due_amount'] : null;
$exams = isset($can['exam']) ? spd_exams($con, $sid) : [];
$nextExams = array_slice(spd_upcoming_exams($exams), 0, 4);
$results = isset($can['exam']) ? array_values(array_filter(spd_results($con, $sid, $ctx['branch']), fn($r) => $r['published'])) : [];
$books = isset($can['library']) ? array_values(array_filter(spd_books($con, $sid), fn($b) => in_array($b['status'], ['issued', 'pending'], true))) : [];
$att = spd_attendance($con, $sid);
$coming = array_slice(spd_upcoming($con, $ctx['branch'], $ctx['class']), 0, 6);
$notices = spd_notices($con, 4);

$first = explode(' ', trim((string)$s['studentname']))[0];
$hr = (int)date('H');
$greet = $hr < 12 ? 'Good morning' : ($hr < 17 ? 'Good afternoon' : 'Good evening');
$day = function ($d) {
    $n = (int)floor((strtotime(date('Y-m-d', strtotime($d))) - strtotime(date('Y-m-d'))) / 86400);
    return $n === 0 ? 'Today' : ($n === 1 ? 'Tomorrow' : ($n < 7 ? date('l', strtotime($d)) : date('d M', strtotime($d))));
};

sp_header('Home', 'home');
?>
<style>
    .hm-hero { display: flex; gap: 16px; align-items: center; flex-wrap: wrap; }
    .hm-hero h1 { font-size: 1.45rem; font-weight: 700; color: #012970; margin: 0; }
    .hm-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; color: var(--rm-sub); font-size: .9rem; margin-top: 2px; }
    .hm-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
    .hm-tile { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px; text-decoration: none; color: var(--rm-ink); display: flex; gap: 10px; align-items: center; background: #fff; }
    .hm-tile:hover { border-color: var(--rm-brand); color: var(--rm-brand); }
    .hm-tile i { font-size: 1.2rem; color: var(--rm-brand); }
    .hm-fee .v { font-size: 1.8rem; font-weight: 800; }
    .hm-date { width: 46px; text-align: center; border-radius: 10px; overflow: hidden; border: 1px solid var(--rm-line); flex: none; background: #fff; }
    .hm-date b { display: block; background: var(--rm-brand); color: #fff; font-size: .66rem; text-transform: uppercase; padding: 1px 0; }
    .hm-date span { display: block; font-weight: 700; font-size: 1.05rem; padding: 1px 0; }
    .hm-date.hol b { background: var(--rm-ok); }
</style>

<div class="card">
    <div class="card-body pt-4">
        <div class="hm-hero">
            <?php echo sp_avatar($s, 60); ?>
            <div class="flex-grow-1">
                <h1><?php echo sp_e("$greet, $first!"); ?></h1>
                <div class="hm-meta">
                    <span><i class="bi bi-hash"></i><?php echo sp_e($sid); ?></span>
                    <?php if ($ctx['class']): ?><span><i class="bi bi-mortarboard"></i> <?php echo sp_e(trim($ctx['class'] . ($ctx['category'] ? ' · ' . $ctx['category'] : ''))); ?></span><?php endif; ?>
                    <?php if ($ctx['branch_name']): ?><span><i class="bi bi-geo-alt"></i> <?php echo sp_e($ctx['branch_name']); ?></span><?php endif; ?>
                    <span class="sp-pill <?php echo $ctx['status'] === 'Active' ? 'ok' : ''; ?>"><?php echo sp_e($ctx['status'] ?: '—'); ?></span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <?php if ($fee !== null || isset($can['fees'])): ?>
        <div class="col-md-6 col-xl-4">
            <div class="sp-stat hm-fee">
                <div class="k">Fees · <?php echo date('F Y'); ?></div>
                <?php if ($due === null): ?>
                    <div class="v" style="font-size:1.1rem">No fee plan set</div>
                    <div class="n">Please ask your centre in-charge.</div>
                <?php elseif ($due > 0.5): ?>
                    <div class="v text-danger"><?php echo sp_money($due); ?></div>
                    <div class="n">due<?php echo $fee['carry_forward'] > 0.5 ? ' (includes ' . sp_money($fee['carry_forward']) . ' from earlier months)' : ''; ?>. Please pay by the <?php echo FL_ONTIME_DAY; ?>th.</div>
                    <div class="d-flex gap-2 mt-2">
                        <?php if (isset($can['payment'])): ?><a class="btn btn-sm btn-primary" href="payment.php"><i class="bi bi-credit-card"></i> Pay now</a><?php endif; ?>
                        <?php if (isset($can['fees'])): ?><a class="btn btn-sm btn-outline-primary" href="myfees.php">Details</a><?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="v text-success"><i class="bi bi-check-circle-fill"></i> All paid</div>
                    <div class="n"><?php echo $due < -0.5 ? sp_money(-$due) . ' paid in advance.' : 'Nothing due this month. Thank you!'; ?></div>
                    <?php if (isset($can['fees'])): ?><a class="btn btn-sm btn-outline-primary mt-2" href="myfees.php">See my fees</a><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <div class="col-md-6 col-xl-4">
        <div class="sp-stat">
            <div class="k">Attendance</div>
            <div class="v"><?php echo (int)$att['month']; ?> <span style="font-size:1rem;font-weight:600">day<?php echo (int)$att['month'] === 1 ? '' : 's'; ?></span></div>
            <div class="n">present in <?php echo date('F'); ?> · <?php echo (int)$att['last30']; ?> in the last 30 days</div>
            <div class="n"><?php echo $att['last_seen'] ? 'Last seen ' . sp_e(sp_date($att['last_seen'], 'd M Y')) : 'No attendance recorded yet'; ?></div>
        </div>
    </div>
    <?php if (isset($can['exam'])): ?>
        <div class="col-md-6 col-xl-4">
            <div class="sp-stat">
                <div class="k">Next exam</div>
                <?php if ($nextExams): $x = $nextExams[0]; ?>
                    <div class="v" style="font-size:1.15rem"><?php echo sp_e($x['subject']); ?> <span class="sp-pill info"><?php echo sp_e($x['kind']); ?></span></div>
                    <div class="n"><?php echo sp_e($day($x['date']) . ', ' . sp_date($x['date'], 'd M Y') . ' · ' . $x['exam']); ?></div>
                <?php else: ?>
                    <div class="v" style="font-size:1.1rem">None scheduled</div>
                <?php endif; ?>
                <?php if ($results): ?><div class="n mt-1"><i class="bi bi-trophy"></i> <a href="exam.php#results">Result out: <?php echo sp_e($results[0]['exam_type'] . ' ' . $results[0]['academic_year']); ?></a></div><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Coming up <span>· next few weeks</span></h5>
                <?php if (!$coming && !$nextExams): ?>
                    <div class="sp-empty">Nothing scheduled right now.</div>
                <?php else: ?>
                    <ul class="sp-list">
                        <?php
                        $items = array_merge(
                            array_map(fn($x) => ['date' => $x['date'], 'title' => $x['subject'] . ' exam', 'kind' => $x['kind'] . ' · ' . $x['exam'], 'time' => '', 'note' => '', 'cls' => ''], $nextExams),
                            array_map(fn($c) => $c + ['cls' => $c['kind'] === 'Holiday' ? 'hol' : ''], $coming)
                        );
                        usort($items, fn($a, $b) => strcmp($a['date'], $b['date']));
                        foreach (array_slice($items, 0, 7) as $it): $t = strtotime($it['date']); ?>
                            <li>
                                <div class="hm-date <?php echo $it['cls']; ?>"><b><?php echo date('M', $t); ?></b><span><?php echo date('j', $t); ?></span></div>
                                <div>
                                    <div class="t"><?php echo sp_e($it['title']); ?></div>
                                    <small><?php echo sp_e(trim($day($it['date']) . ' · ' . $it['kind'] . ($it['time'] ? ' · ' . $it['time'] : ''), ' ·')); ?></small>
                                    <?php if ($it['note']): ?><small><?php echo sp_e(mb_strimwidth($it['note'], 0, 140, '…')); ?></small><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Notices</h5>
                <?php if (!$notices): ?>
                    <div class="sp-empty">No notices right now.</div>
                <?php else: ?>
                    <ul class="sp-list">
                        <?php foreach ($notices as $n): ?>
                            <li>
                                <span class="ic"><i class="bi bi-megaphone"></i></span>
                                <div class="flex-grow-1">
                                    <div class="t"><?php echo sp_e(html_entity_decode((string)$n['subject'], ENT_QUOTES, 'UTF-8')); ?></div>
                                    <small><?php echo sp_e(sp_date($n['date']) . ($n['refnumber'] ? ' · Ref. ' . $n['refnumber'] : '')); ?></small>
                                    <?php $body = trim(html_entity_decode(strip_tags(html_entity_decode((string)$n['noticebody'], ENT_QUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8')); if ($body !== ''): ?>
                                        <small><?php echo sp_e(mb_strimwidth($body, 0, 180, '…')); ?></small>
                                    <?php endif; ?>
                                    <?php if (!empty($n['url'])): ?><a class="small" href="<?php echo sp_e($n['url']); ?>" target="_blank" rel="noopener">Open notice</a><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <?php if (isset($can['library'])): ?>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title d-flex justify-content-between">My books <a class="small fw-semibold" href="library.php">Library <i class="bi bi-arrow-right"></i></a></h5>
                    <?php if (!$books): ?>
                        <div class="sp-empty">No books with you. <a href="library.php">Find a book</a></div>
                    <?php else: ?>
                        <ul class="sp-list">
                            <?php foreach ($books as $b): ?>
                                <li>
                                    <span class="ic"><i class="bi bi-book"></i></span>
                                    <div class="flex-grow-1">
                                        <div class="t"><?php echo sp_e($b['title']); ?></div>
                                        <small><?php
                                            if ($b['status'] === 'pending') echo 'Requested · collect from your centre';
                                            elseif ($b['overdue']) echo '<span class="text-danger fw-semibold">Overdue since ' . sp_e(sp_date($b['due_date'])) . '. Please return it.</span>';
                                            else echo 'Return by ' . sp_e(sp_date($b['due_date']));
                                        ?></small>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Quick links</h5>
                <div class="hm-tiles">
                    <?php foreach ($can as $k => $p): if ($k === 'home') continue; ?>
                        <a class="hm-tile" href="<?php echo sp_e($p[1]); ?>"><i class="bi <?php echo sp_e($p[2]); ?>"></i><span><?php echo sp_e($p[0]); ?></span></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Need help?</h5>
                <?php echo sp_help(); ?>
            </div>
        </div>
    </div>
</div>
<?php
sp_footer();
