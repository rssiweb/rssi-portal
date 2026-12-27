<?php
/**
 * "Interview didn't go ahead?" box, its three dialogs and the interview history.
 * Included by technical_interview.php and hr_interview.php after the applicant card. Needs util/interview_outcome.php.
 *
 * Expects: $con, $applicant, $ioRound ('tech'|'hr'), $ioCanAct, $ioOpen, $ioEvents, $ioSelf (this page's URL for the applicant), $h
 */
$ioR = io_round($ioRound);
$ioSt = (string)($applicant['application_status'] ?? '');
$ioWhen = $applicant[$ioR['col']] ?? null;
$ioNice = fn($t) => $t ? date('d M Y, g:i a', strtotime($t)) : '';
$ioMoves = io_move_count($ioEvents, $ioRound);
$ioPrefs = ($ioRound === 'tech' && $ioOpen && function_exists('isl_ready') && isl_ready($con)) ? isl_get_prefs($con, (string)$applicant['application_number']) : [];
$ioMin = date('Y-m-d\TH:i');
$ioOpt = function ($key) use ($h) {
    $o = '<option value="">Choose a reason</option>';
    foreach (IO_REASONS[$key] as $k => $v) $o .= '<option value="' . $h($k) . '">' . $h($v) . '</option>';
    return $o;
};
$ioWho = (string)($applicant[$ioR['who']] ?? '');
$ioWhoLabel = $ioWho === '' ? 'Admin' : (strpos($ioWho, 'role:') === 0 ? 'anyone with role ' . substr($ioWho, 5) . ', or Admin' : 'the assigned interviewer or Admin');
?>
<style>
    .io-box { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; }
    .io-box .t { font-weight: 700; color: #111827; margin-right: 6px; }
    .io-hist { list-style: none; margin: 0; padding: 0; }
    .io-hist li { display: grid; grid-template-columns: 22px minmax(0, 1fr); gap: 10px; padding: 8px 0; border-bottom: 1px solid #eceff4; font-size: 14px; }
    .io-hist li:last-child { border-bottom: 0; }
    .io-hist i { color: #9aa4b2; margin-top: 2px; }
    .io-hist .m { color: #6b7280; font-size: 12.5px; }
    .io-hist .n { color: #4b5563; font-size: 13px; white-space: pre-wrap; margin-top: 2px; }
    .io-modal .modal-content { border-radius: 16px; }
    .io-modal .form-label { font-weight: 600; font-size: 14px; }
    .io-seg { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .io-seg label { border: 1px solid #e3e7ee; border-radius: 10px; padding: 9px 12px; cursor: pointer; font-size: 14px; display: flex; gap: 8px; align-items: flex-start; }
    .io-seg label small { display: block; color: #6b7280; font-size: 12.5px; }
    .io-seg label:has(input:checked) { border-color: #9dbcf5; background: #eef3fd; }
    .io-seg input { margin-top: 3px; }
    .io-picks { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
    .io-picks button { border: 1px solid #e3e7ee; background: #fff; border-radius: 16px; font-size: 12.5px; padding: 3px 10px; color: #374151; }
    .io-picks button:hover { background: #eef3fd; }
</style>

<?php if ($ioSt === $ioR['incomplete']): ?>
    <div class="ti-card"><div class="ti-note warn"><i class="bi bi-pause-circle"></i><div>
        This <?php echo $h(strtolower($ioR['label'])); ?> was <strong>not completed</strong> and is waiting for a new date.
        <?php echo $ioCanAct ? 'Use <strong>Reschedule</strong> below to set it.' : 'The interviewer or Admin will set a new date.'; ?>
    </div></div></div>
<?php elseif ($ioSt === 'Interview Not Completed' && ($ioRound === 'hr' ? !empty($applicant['hr_interview_schedule']) : empty($applicant['hr_interview_schedule']))): ?>
    <?php $ioUntil = io_cooling_until($applicant); ?>
    <div class="ti-card"><div class="ti-note err"><i class="bi bi-x-octagon"></i><div>
        The interview could not be completed for a reason on the candidate's side, and the application is <strong>closed</strong>.
        <?php if ($ioUntil): ?>They can apply again from <strong><?php echo $h(date('d M Y', strtotime($ioUntil))); ?></strong>.<?php endif; ?>
        To give another chance, set a new time in the <a href="applicant_profile.php?application_number=<?php echo urlencode($applicant['application_number']); ?>">applicant profile</a>.
    </div></div></div>
<?php endif; ?>

<?php if ($ioOpen): ?>
    <div class="ti-card">
        <div class="io-box">
            <span class="t"><i class="bi bi-calendar2-x me-1"></i>Interview didn't go ahead?</span>
            <?php if ($ioCanAct): ?>
                <button type="button" class="ti-btn soft" data-bs-toggle="modal" data-bs-target="#ioResched"><i class="bi bi-calendar2-week"></i> Reschedule</button>
                <?php if ($ioSt === $ioR['scheduled']): ?>
                    <button type="button" class="ti-btn soft" data-bs-toggle="modal" data-bs-target="#ioIncomplete"><i class="bi bi-hourglass-split"></i> Incomplete</button>
                <?php endif; ?>
                <button type="button" class="ti-btn soft" style="color:#b3261e" data-bs-toggle="modal" data-bs-target="#ioNoShow"><i class="bi bi-person-slash"></i> No-show</button>
                <span class="ti-sub ms-auto">The applicant is emailed. Your reason stays internal.</span>
            <?php else: ?>
                <span class="ti-sub">Only <?php echo $h($ioWhoLabel); ?> can reschedule this interview or mark it incomplete or no-show.</span>
            <?php endif; ?>
        </div>
        <?php if ($ioMoves >= 2): ?>
            <div class="ti-note warn mt-3"><i class="bi bi-exclamation-triangle"></i><div>This <?php echo $h(strtolower($ioR['label'])); ?> has already been moved <?php echo (int)$ioMoves; ?> times.</div></div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($ioEvents): ?>
    <div class="ti-card">
        <div class="fw-bold mb-1" style="font-size:15px;color:#111827"><i class="bi bi-clock-history me-1" style="color:#9aa4b2"></i> Interview history</div>
        <ul class="io-hist">
            <?php foreach ($ioEvents as $e):
                $icon = ['rescheduled' => 'bi-calendar2-week', 'incomplete' => 'bi-hourglass-split', 'closed' => 'bi-x-octagon', 'no_show' => 'bi-person-slash',
                         'reopened' => 'bi-arrow-counterclockwise', 'scheduled' => 'bi-calendar-check', 'cooling_waived' => 'bi-unlock'][$e['action']] ?? 'bi-dot'; ?>
                <li><i class="bi <?php echo $icon; ?>"></i><div>
                    <div><?php echo $h(io_event_text($e)); ?></div>
                    <div class="m"><?php echo $h(date('d M Y, g:i a', strtotime($e['created_on']))); ?><?php if ($e['created_by']): ?> · by <?php echo $h(($e['by_name'] ?: $e['created_by']) . ' (' . $e['created_by'] . ')'); ?><?php endif; ?></div>
                    <?php if ($e['note']): ?><div class="n"><?php echo $h($e['note']); ?></div><?php endif; ?>
                </div></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($ioOpen && $ioCanAct): ?>
    <!-- Reschedule -->
    <div class="modal fade io-modal" id="ioResched" tabindex="-1" aria-labelledby="ioReschedT" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><form class="modal-content io-form" method="post" action="<?php echo $h($ioSelf); ?>">
            <input type="hidden" name="action" value="reschedule">
            <div class="modal-header border-0"><h5 class="modal-title fw-bold" id="ioReschedT">Reschedule the <?php echo $h(strtolower($ioR['label'])); ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body pt-0">
                <?php if ($ioWhen): ?><p class="ti-sub">Now: <?php echo $h($ioNice($ioWhen)); ?></p><?php endif; ?>
                <label class="form-label" for="ioRtime">New date and time</label>
                <input type="datetime-local" class="form-control" id="ioRtime" name="new_time" min="<?php echo $ioMin; ?>" required>
                <?php if ($ioPrefs): ?>
                    <div class="io-picks" aria-label="Times the applicant prefers"><span class="ti-sub">Applicant prefers:</span>
                        <?php foreach ($ioPrefs as $p): if (strtotime($p['slot_start']) < time()) continue; ?>
                            <button type="button" data-time="<?php echo $h(date('Y-m-d\TH:i', strtotime($p['slot_start']))); ?>" data-for="ioRtime"><?php echo $h(isl_label($p['slot_start'], $p['slot_end'])); ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <label class="form-label mt-3" for="ioRreason">Reason</label>
                <select class="form-select" id="ioRreason" name="reason" required><?php echo $ioOpt('reschedule'); ?></select>
                <label class="form-label mt-3" for="ioRnote">Note <span class="ti-sub fw-normal">(internal, needed for "Other")</span></label>
                <textarea class="form-control" id="ioRnote" name="note" rows="2" maxlength="1000"></textarea>
            </div>
            <div class="modal-footer border-0"><button type="button" class="ti-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="ti-btn blue"><i class="bi bi-calendar2-check"></i> Move and email applicant</button></div>
        </form></div>
    </div>

    <?php if ($ioSt === $ioR['scheduled']): ?>
        <!-- Incomplete -->
        <div class="modal fade io-modal" id="ioIncomplete" tabindex="-1" aria-labelledby="ioIncT" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><form class="modal-content io-form" method="post" action="<?php echo $h($ioSelf); ?>">
                <input type="hidden" name="action" value="incomplete">
                <div class="modal-header border-0"><h5 class="modal-title fw-bold" id="ioIncT">The interview could not be completed</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body pt-0">
                    <div class="form-label">Whose side was the reason on?</div>
                    <div class="io-seg">
                        <label><input type="radio" name="side" value="ours" required><span>Our side<small>Centre, panel or a technical issue</small></span></label>
                        <label><input type="radio" name="side" value="candidate"><span>Candidate's side<small>Left, late, refused, not prepared…</small></span></label>
                    </div>
                    <div id="ioIncMore" hidden>
                        <label class="form-label mt-3" for="ioIreason">Reason</label>
                        <select class="form-select" id="ioIreason" name="reason" required></select>
                        <div class="form-label mt-3">What happens next?</div>
                        <div class="io-seg" id="ioNextOurs">
                            <label><input type="radio" name="next" value="now"><span>Set the new date now</span></label>
                            <label><input type="radio" name="next" value="later"><span>Date to be decided<small>Stays in the bell until someone sets it</small></span></label>
                        </div>
                        <div class="io-seg" id="ioNextCand" hidden>
                            <label><input type="radio" name="next" value="again"><span>Give another chance<small>Set a new date</small></span></label>
                            <label><input type="radio" name="next" value="close"><span>Close the interview<small>Application closed; they can apply again after <?php echo IO_COOLING_MONTHS; ?> months</small></span></label>
                        </div>
                        <div id="ioItimeWrap" hidden>
                            <label class="form-label mt-3" for="ioItime">New date and time</label>
                            <input type="datetime-local" class="form-control" id="ioItime" name="new_time" min="<?php echo $ioMin; ?>">
                            <?php if ($ioPrefs): ?>
                                <div class="io-picks"><span class="ti-sub">Applicant prefers:</span>
                                    <?php foreach ($ioPrefs as $p): if (strtotime($p['slot_start']) < time()) continue; ?>
                                        <button type="button" data-time="<?php echo $h(date('Y-m-d\TH:i', strtotime($p['slot_start']))); ?>" data-for="ioItime"><?php echo $h(isl_label($p['slot_start'], $p['slot_end'])); ?></button>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <label class="form-label mt-3" for="ioInote">Note <span class="ti-sub fw-normal">(internal, e.g. how far it got)</span></label>
                        <textarea class="form-control" id="ioInote" name="note" rows="2" maxlength="1000"></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0"><button type="button" class="ti-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="ti-btn blue" id="ioIsubmit"><i class="bi bi-check2"></i> Save and email applicant</button></div>
            </form></div>
        </div>
    <?php endif; ?>

    <!-- No-show -->
    <div class="modal fade io-modal" id="ioNoShow" tabindex="-1" aria-labelledby="ioNsT" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><form class="modal-content io-form" method="post" action="<?php echo $h($ioSelf); ?>">
            <input type="hidden" name="action" value="no_show">
            <div class="modal-header border-0"><h5 class="modal-title fw-bold" id="ioNsT">Mark as a no-show</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body pt-0">
                <p class="ti-sub">The applicant is emailed and the interview closes. They can apply again after <?php echo IO_COOLING_MONTHS; ?> months.</p>
                <label class="form-label" for="ioNreason">Reason</label>
                <select class="form-select" id="ioNreason" name="reason" required><?php echo $ioOpt('no_show'); ?></select>
                <label class="form-label mt-3" for="ioNnote">Note <span class="ti-sub fw-normal">(internal, needed for "Other")</span></label>
                <textarea class="form-control" id="ioNnote" name="note" rows="2" maxlength="1000"></textarea>
            </div>
            <div class="modal-footer border-0"><button type="button" class="ti-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="ti-btn blue" style="background:#b3261e"><i class="bi bi-person-slash"></i> Mark no-show</button></div>
        </form></div>
    </div>

    <script>
        (function () {
            const reasons = <?php echo json_encode(['ours' => IO_REASONS['incomplete_ours'], 'candidate' => IO_REASONS['incomplete_candidate']]); ?>;
            document.querySelectorAll('.io-picks button[data-time]').forEach(b => b.addEventListener('click', () => {
                const f = document.getElementById(b.dataset.for); f.value = b.dataset.time; f.dispatchEvent(new Event('change'));
            }));
            const inc = document.getElementById('ioIncomplete');
            if (inc) {
                const form = inc.querySelector('form'), more = document.getElementById('ioIncMore'), sel = document.getElementById('ioIreason');
                const ours = document.getElementById('ioNextOurs'), cand = document.getElementById('ioNextCand');
                const tWrap = document.getElementById('ioItimeWrap'), t = document.getElementById('ioItime'), btn = document.getElementById('ioIsubmit');
                const side = () => (form.querySelector('input[name=side]:checked') || {}).value;
                const next = () => (form.querySelector('input[name=next]:checked') || {}).value;
                const sync = () => {
                    const needT = ['now', 'again'].includes(next());
                    tWrap.hidden = !needT; t.required = needT;
                    btn.innerHTML = next() === 'close' ? '<i class="bi bi-x-octagon"></i> Close and email applicant' : '<i class="bi bi-check2"></i> Save and email applicant';
                    btn.style.background = next() === 'close' ? '#b3261e' : '';
                };
                form.querySelectorAll('input[name=side]').forEach(r => r.addEventListener('change', () => {
                    more.hidden = false;
                    sel.innerHTML = '<option value="">Choose a reason</option>' + Object.entries(reasons[side()]).map(([k, v]) => `<option value="${k}">${v}</option>`).join('');
                    ours.hidden = side() !== 'ours'; cand.hidden = side() !== 'candidate';
                    form.querySelectorAll('input[name=next]').forEach(n => { n.checked = false; n.required = false; });
                    (side() === 'ours' ? ours : cand).querySelector('input').required = true;
                    sync();
                }));
                form.querySelectorAll('input[name=next]').forEach(r => r.addEventListener('change', sync));
            }
            document.querySelectorAll('.io-form').forEach(f => f.addEventListener('submit', e => {
                const note = f.querySelector('textarea[name=note]'), why = f.querySelector('select[name=reason]');
                note.required = why && why.value === 'other';
                if (!f.checkValidity()) { e.preventDefault(); const bad = f.querySelector(':invalid'); if (bad) bad.reportValidity(); return; }
                if (f.querySelector('input[name=next]:checked')?.value === 'close' && !confirm('Close this application? The applicant is emailed and can apply again only after <?php echo IO_COOLING_MONTHS; ?> months.')) { e.preventDefault(); return; }
                const b = f.querySelector('button[type=submit]'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving';
            }));
        })();
    </script>
<?php endif; ?>
