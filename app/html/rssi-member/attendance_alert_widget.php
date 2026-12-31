<?php
/**
 * Home page alert: the logged-in associate's own attendance days that need attention.
 * Rules: attendance_issues.php (same as attendance_followup.php). Items: attendance_alerts.php.
 * One slim line on the home page; "Fix now" opens a side panel with each day and its action.
 * "Remind me later" hides the line for the rest of the day (cookie), except when a deadline is today or tomorrow.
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
        $aaCookie = 'aa_later_' . preg_replace('/[^A-Za-z0-9]/', '', (string)$associatenumber);
        $aaSnoozed = !$aaUrgent && ($_COOKIE[$aaCookie] ?? '') === date('Y-m-d');
        if (!$aaSnoozed):
            $aaNext = $aaOpen ? $aaOpen[0] : null;
?>
<style>
    .aa-line { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; background: #fff; border: 1px solid #f3dfc4; border-left: 4px solid #f0a14a; border-radius: 12px; padding: 10px 14px; margin-bottom: 1.1rem; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); transition: opacity .25s, transform .25s; }
    .aa-line.urgent { border-color: #f3cfcf; border-left-color: #dc4c4c; }
    .aa-line.bye { opacity: 0; transform: translateY(-4px); }
    .aa-line .aa-ico { width: 32px; height: 32px; border-radius: 10px; background: #fff1e0; color: #c2610c; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; flex: none; }
    .aa-line.urgent .aa-ico { background: #fde8e8; color: #c81e1e; }
    .aa-line .aa-txt { flex: 1 1 260px; min-width: 0; font-size: 14px; color: #374151; }
    .aa-line .aa-txt b { color: #1f2544; font-weight: 600; }
    .aa-line .aa-txt .due { color: #b42318; font-weight: 600; }
    .aa-line .aa-later { border: 0; background: none; color: #6b7280; font-size: 13px; padding: 4px 6px; border-radius: 8px; }
    .aa-line .aa-later:hover { background: #f3f4f6; color: #374151; }
    .aa-line .aa-fix { border-radius: 9px; font-weight: 600; padding: 5px 14px; }
    .aa-note { font-size: 13px; color: #6b7280; margin: -0.6rem 0 1.1rem 4px; }
    /* side panel */
    .aa-panel { width: 440px !important; max-width: 100%; }
    .aa-panel .offcanvas-header { border-bottom: 1px solid #eef0f5; align-items: flex-start; }
    .aa-panel .offcanvas-title { font-size: 16px; font-weight: 700; color: #1f2544; }
    .aa-panel .aa-sub { font-size: 13px; color: #5d6478; margin-top: 2px; }
    .aa-list { display: flex; flex-direction: column; gap: .6rem; }
    .aa-item { border: 1px solid #eef0f5; border-radius: 12px; padding: .7rem .8rem; background: #fff; }
    .aa-item .top { display: flex; gap: .7rem; align-items: flex-start; }
    .aa-date { min-width: 52px; text-align: center; border-radius: 9px; background: #f3f5fb; padding: .25rem .3rem; line-height: 1.15; flex: none; }
    .aa-date b { display: block; font-size: 17px; color: #1f2544; }
    .aa-date span { font-size: 11px; color: #6b7280; text-transform: uppercase; }
    .aa-body { flex: 1; min-width: 0; }
    .aa-issue { font-weight: 600; font-size: 14px; }
    .aa-action { font-size: 13px; color: #4b5563; }
    .aa-left { font-size: 12px; font-weight: 600; border-radius: 999px; padding: 2px 9px; white-space: nowrap; }
    .aa-left.ok { background: #e7f6ec; color: #1e7b3c; } .aa-left.soon { background: #fff1d6; color: #9a5b00; } .aa-left.now { background: #ffe1e1; color: #b42318; }
    .aa-btns { display: flex; gap: .4rem; align-items: center; flex-wrap: wrap; margin-top: .55rem; padding-left: calc(52px + .7rem); }
    .aa-closed { margin-top: 1rem; font-size: 13px; color: #5d6478; }
    .aa-closed summary { cursor: pointer; font-weight: 600; }
    .aa-closed ul { margin: .4rem 0 0; padding-left: 1.1rem; }
    .aa-panel .offcanvas-footer { border-top: 1px solid #eef0f5; padding: .75rem 1rem; display: flex; gap: .5rem; align-items: center; }
</style>

<div class="aa-line <?= $aaUrgent ? 'urgent' : '' ?>" id="attendanceAlert" role="region" aria-label="Attendance needs your attention">
    <span class="aa-ico"><i class="bi bi-calendar-x"></i></span>
    <span class="aa-txt">
        <?php if ($aaOpen): ?>
            <b><?= count($aaOpen) ?> attendance <?= count($aaOpen) === 1 ? 'day needs' : 'days need' ?> action</b> ·
            <?php if ($aaNext['days_left'] <= 0): ?><span class="due">last day today</span>
            <?php elseif ($aaNext['days_left'] === 1): ?><span class="due">next deadline tomorrow</span>
            <?php else: ?>next deadline <b><?= $aaE(date('D, j M', strtotime($aaNext['deadline']))) ?></b><?php endif; ?>
        <?php else: ?>
            <b><?= count($aaClosed) ?> attendance <?= count($aaClosed) === 1 ? 'day' : 'days' ?></b> this month can no longer be fixed with an exception
        <?php endif; ?>
    </span>
    <?php if (!$aaUrgent): ?><button type="button" class="aa-later" id="aaLater" title="Hide this until tomorrow">Remind me later</button><?php endif; ?>
    <button type="button" class="btn btn-sm <?= $aaUrgent ? 'btn-danger' : 'btn-primary' ?> aa-fix" data-bs-toggle="offcanvas" data-bs-target="#aaPanel" aria-controls="aaPanel"><?= $aaOpen ? 'Fix now' : 'See days' ?> <i class="bi bi-arrow-right-short"></i></button>
</div>

<div class="offcanvas offcanvas-end aa-panel" tabindex="-1" id="aaPanel" aria-labelledby="aaPanelTitle">
    <div class="offcanvas-header">
        <div>
            <h5 class="offcanvas-title" id="aaPanelTitle">Attendance needs your attention</h5>
            <div class="aa-sub">
                <?php if ($aaOpen): ?>Exceptions can be raised only within <?= ATT_EXCEPTION_WINDOW ?> days of the date. Days you have already applied for are not listed.
                <?php else: ?>The exception window for these days has closed. Apply for leave or talk to your supervisor.<?php endif; ?>
            </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body">
        <?php if ($aaOpen): ?>
            <div class="aa-list">
                <?php foreach ($aaOpen as $it):
                    $cls = $it['days_left'] <= 0 ? 'now' : ($it['days_left'] === 1 ? 'soon' : 'ok'); ?>
                    <div class="aa-item">
                        <div class="top">
                            <div class="aa-date"><b><?= date('j', strtotime($it['date'])) ?></b><span><?= date('M, D', strtotime($it['date'])) ?></span></div>
                            <div class="aa-body">
                                <div class="d-flex justify-content-between gap-2 flex-wrap">
                                    <div class="aa-issue" style="color: <?= $aaE($it['color']) ?>"><?= $aaE($it['label']) ?></div>
                                    <span class="aa-left <?= $cls ?>"><?= $aaE(att_left_text($it['days_left'])) ?></span>
                                </div>
                                <div class="aa-action"><?= $aaE($it['action']) ?> Raise by <strong><?= date('D, j M', strtotime($it['deadline'])) ?></strong>.</div>
                            </div>
                        </div>
                        <?php if ($it['exc_type'] || $it['leave']): ?>
                            <div class="aa-btns">
                                <?php if ($it['exc_type']): ?><a href="exception-portal.php" class="btn btn-sm btn-primary"><i class="bi bi-clock-history"></i> Raise exception</a><?php endif; ?>
                                <?php if ($it['leave']): ?><a href="leave.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-calendar-plus"></i> Apply leave</a><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($aaClosed): ?>
            <details class="aa-closed" <?= $aaOpen ? '' : 'open' ?>>
                <summary><?= count($aaClosed) ?> earlier <?= count($aaClosed) === 1 ? 'day' : 'days' ?> can no longer be fixed with an exception</summary>
                <ul>
                    <?php foreach ($aaClosed as $it): ?>
                        <li><?= date('D, j M', strtotime($it['date'])) ?>: <?= $aaE($it['label']) ?><?= $it['leave'] ? ' &middot; <a href="leave.php">apply for leave</a>' : '' ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="mt-1">Talk to your supervisor if any of these is wrong.</div>
            </details>
        <?php endif; ?>
    </div>
    <?php if (class_exists('MenuConfig') && MenuConfig::canAccessPage('attendance_followup.php')): ?>
        <div class="offcanvas-footer"><a href="attendance_followup.php" class="small text-decoration-none">See the whole month <i class="bi bi-chevron-right"></i></a></div>
    <?php endif; ?>
</div>

<script>
    (function () {
        const later = document.getElementById('aaLater');
        if (!later) return;
        later.addEventListener('click', () => {
            // hide until tomorrow (the line comes back by itself when a deadline is today or tomorrow)
            // the server's date (India time), so it matches what the server checks
            document.cookie = <?= json_encode($aaCookie) ?> + '=' + <?= json_encode(date('Y-m-d')) ?> + '; max-age=' + <?= max(60, strtotime('tomorrow') - time()) ?> + '; path=/; SameSite=Lax';
            const line = document.getElementById('attendanceAlert');
            line.classList.add('bye');
            setTimeout(() => { line.outerHTML = '<div class="aa-note"><i class="bi bi-bell-slash"></i> Hidden until tomorrow. You can still find it in the notification bell.</div>'; }, 250);
        });
    })();
</script>
<?php
        endif;
    endif;
endif;
