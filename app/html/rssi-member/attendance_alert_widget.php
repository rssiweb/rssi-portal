<?php
/**
 * Home page alert: the logged-in associate's own attendance days that need attention this month.
 * Rules: attendance_issues.php (same as attendance_followup.php). Items: attendance_alerts.php.
 * Shows nothing when everything is in order.
 */
if (!empty($associatenumber) && ($filterstatus ?? '') === 'Active'):
    require_once __DIR__ . '/attendance_alerts.php';
    require_once __DIR__ . '/config/menu_config.php';
    $aaItems = att_my_open_items($con, (string)$associatenumber);
    if ($aaItems):
        $aaOpen   = array_values(array_filter($aaItems, fn($i) => $i['open']));
        $aaClosed = array_values(array_filter($aaItems, fn($i) => !$i['open']));
        $aaE = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $aaUrgent = $aaOpen && $aaOpen[0]['days_left'] <= 1;
?>
<style>
    .aa-card { border: 1px solid #ffd8a8; background: linear-gradient(180deg, #fff8ef 0%, #fff 120px); border-radius: 14px; padding: 1rem 1.2rem; margin-bottom: 1.2rem; }
    .aa-card.urgent { border-color: #f5b5b5; background: linear-gradient(180deg, #fff3f3 0%, #fff 120px); }
    .aa-head { display: flex; align-items: center; gap: .75rem; flex-wrap: wrap; }
    .aa-ico { width: 40px; height: 40px; border-radius: 12px; background: #ffe8cc; color: #c2410c; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
    .aa-card.urgent .aa-ico { background: #ffe0e0; color: #c81e1e; }
    .aa-title { font-weight: 600; color: #1f2544; font-size: 15.5px; }
    .aa-sub { color: #5d6478; font-size: 13px; }
    .aa-toggle { margin-left: auto; font-size: 13px; }
    .aa-list { margin-top: .8rem; display: flex; flex-direction: column; gap: .5rem; }
    .aa-item { display: flex; gap: .75rem; align-items: flex-start; background: #fff; border: 1px solid #eef0f5; border-radius: 10px; padding: .6rem .75rem; flex-wrap: wrap; }
    .aa-date { min-width: 64px; text-align: center; border-radius: 8px; background: #f3f5fb; padding: .25rem .4rem; line-height: 1.15; }
    .aa-date b { display: block; font-size: 17px; color: #1f2544; }
    .aa-date span { font-size: 11px; color: #6b7280; text-transform: uppercase; }
    .aa-body { flex: 1 1 260px; min-width: 0; }
    .aa-issue { font-weight: 600; font-size: 14px; }
    .aa-action { font-size: 13px; color: #4b5563; }
    .aa-left { font-size: 12px; font-weight: 600; border-radius: 999px; padding: 2px 9px; white-space: nowrap; }
    .aa-left.ok { background: #e7f6ec; color: #1e7b3c; }
    .aa-left.soon { background: #fff1d6; color: #9a5b00; }
    .aa-left.now { background: #ffe1e1; color: #b42318; }
    .aa-btns { display: flex; gap: .4rem; align-items: center; flex-wrap: wrap; }
    .aa-closed { margin-top: .7rem; font-size: 13px; color: #5d6478; }
    .aa-closed summary { cursor: pointer; }
    .aa-closed ul { margin: .4rem 0 0; padding-left: 1.1rem; }
</style>

<div class="aa-card <?= $aaUrgent ? 'urgent' : '' ?>" id="attendanceAlert" role="region" aria-label="Attendance needs your attention">
    <div class="aa-head">
        <div class="aa-ico"><i class="bi bi-calendar-x"></i></div>
        <div>
            <div class="aa-title">
                <?php if ($aaOpen): ?>
                    <?= count($aaOpen) ?> attendance <?= count($aaOpen) === 1 ? 'day needs' : 'days need' ?> your attention
                <?php else: ?>
                    Attendance this month needs your attention
                <?php endif; ?>
            </div>
            <div class="aa-sub">
                <?php if ($aaOpen): ?>
                    Exceptions can only be raised within <?= ATT_EXCEPTION_WINDOW ?> days of the date<?= $aaUrgent ? ', and the next deadline is ' . ($aaOpen[0]['days_left'] === 0 ? '<strong>today</strong>' : '<strong>tomorrow</strong>') : '' ?>. Days you have already applied for are not listed.
                <?php else: ?>
                    The exception window for these days has closed. Apply for leave or talk to your supervisor.
                <?php endif; ?>
            </div>
        </div>
        <?php if (class_exists('MenuConfig') && MenuConfig::canAccessPage('attendance_followup.php')): ?>
            <a href="attendance_followup.php" class="aa-toggle text-decoration-none">View month <i class="bi bi-chevron-right"></i></a>
        <?php endif; ?>
    </div>

    <?php if ($aaOpen): ?>
        <div class="aa-list">
            <?php foreach ($aaOpen as $it):
                $cls = $it['days_left'] <= 0 ? 'now' : ($it['days_left'] === 1 ? 'soon' : 'ok'); ?>
                <div class="aa-item">
                    <div class="aa-date"><b><?= date('j', strtotime($it['date'])) ?></b><span><?= date('M, D', strtotime($it['date'])) ?></span></div>
                    <div class="aa-body">
                        <div class="aa-issue" style="color: <?= $aaE($it['color']) ?>"><?= $aaE($it['label']) ?></div>
                        <div class="aa-action"><?= $aaE($it['action']) ?> Raise by <strong><?= date('D, j M', strtotime($it['deadline'])) ?></strong>.</div>
                    </div>
                    <div class="aa-btns">
                        <span class="aa-left <?= $cls ?>"><i class="bi bi-hourglass-split"></i> <?= $aaE(att_left_text($it['days_left'])) ?></span>
                        <?php if ($it['exc_type']): ?>
                            <a href="exception-portal.php" class="btn btn-sm btn-primary"><i class="bi bi-clock-history"></i> Raise exception</a>
                        <?php endif; ?>
                        <?php if ($it['leave']): ?>
                            <a href="leave.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-calendar-plus"></i> Apply leave</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($aaClosed): ?>
        <details class="aa-closed" <?= $aaOpen ? '' : 'open' ?>>
            <summary><?= count($aaClosed) ?> earlier <?= count($aaClosed) === 1 ? 'day' : 'days' ?> this month can no longer be fixed with an exception</summary>
            <ul>
                <?php foreach ($aaClosed as $it): ?>
                    <li><?= date('D, j M', strtotime($it['date'])) ?>: <?= $aaE($it['label']) ?><?= $it['leave'] ? ' &middot; <a href="leave.php">apply for leave</a>' : '' ?></li>
                <?php endforeach; ?>
            </ul>
            <div class="mt-1">Talk to your supervisor if any of these is wrong.</div>
        </details>
    <?php endif; ?>
</div>
<?php
    endif;
endif;
