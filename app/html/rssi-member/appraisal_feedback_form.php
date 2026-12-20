<?php
/**
 * "How did your appraisal discussion go?" card, shown on appraisee_response.php to the appraisee
 * after the IPF is released and before the IPF is shown. Saved by appraisal_feedback_save.php.
 * Needs $array (the goal sheet) and $h (escape function) from the including page.
 */
$afQuestions = ipf_feedback_questions();
$afRatings   = ipf_feedback_rating_labels();
$afChoice = function ($name, $label) use ($h) {
    $out = '<div class="af-q" data-af-detail><div class="af-label">' . $h($label) . '</div><div class="af-opts" role="radiogroup">';
    foreach (['yes' => 'Yes', 'partly' => 'Partly', 'no' => 'No'] as $v => $t) {
        $id = 'af_' . $name . '_' . $v;
        $out .= '<input type="radio" class="btn-check" name="' . $name . '" id="' . $id . '" value="' . $v . '" autocomplete="off">'
              . '<label class="btn af-btn" for="' . $id . '">' . $t . '</label>';
    }
    return $out . '</div></div>';
};
?>
<style>
    .af-card { border: 1px solid #e3e8f7; border-radius: 16px; background: linear-gradient(180deg, #f7f9ff 0%, #fff 140px); padding: 1.5rem 1.6rem; margin-bottom: 1.5rem; scroll-margin-top: 90px; }
    .af-head { display: flex; gap: .9rem; align-items: flex-start; margin-bottom: 1.1rem; }
    .af-icon { width: 44px; height: 44px; border-radius: 12px; background: #e8ecff; color: #4154f1; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0; }
    .af-head h5 { margin: 0 0 .25rem; color: #18214d; font-weight: 600; }
    .af-head p { margin: 0; color: #646d84; font-size: 13.5px; }
    .af-private { display: inline-flex; align-items: center; gap: .35rem; font-size: 12px; color: #4b5675; background: #eef1f8; border-radius: 999px; padding: 2px 10px; margin-top: .5rem; }
    .af-q { padding: .85rem 0; border-top: 1px dashed #e6e9f2; }
    .af-label { font-weight: 600; color: #2b3445; margin-bottom: .5rem; font-size: 14.5px; }
    .af-opts { display: flex; flex-wrap: wrap; gap: .5rem; }
    .af-btn { border: 1.5px solid #d7dcea; background: #fff; color: #3a4257; border-radius: 999px; padding: .35rem 1.05rem; font-size: 14px; }
    .af-btn:hover { border-color: #4154f1; color: #4154f1; background: #fff; }
    .btn-check:checked + .af-btn { background: #4154f1; border-color: #4154f1; color: #fff; }
    .btn-check:focus-visible + .af-btn { box-shadow: 0 0 0 .2rem rgba(65, 84, 241, .25); }
    .af-rate .af-btn { min-width: 92px; text-align: center; }
    .af-rate .af-btn b { display: block; font-size: 16px; line-height: 1.1; }
    .af-rate .af-btn span { font-size: 11.5px; opacity: .85; }
    .af-hide { display: none; }
    .af-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; margin-top: 1rem; }
    .af-err { color: #dc3545; font-size: 13.5px; }
</style>

<div class="af-card" id="discussionFeedback">
    <div class="af-head">
        <div class="af-icon"><i class="bi bi-chat-heart"></i></div>
        <div>
            <h5>Your IPF is ready. First, how did your appraisal discussion go?</h5>
            <p>Please answer before you see your IPF, ratings and comments, so your feedback is about the discussion itself and not the result. It takes less than a minute and can't be changed later.</p>
            <span class="af-private"><i class="bi bi-shield-lock"></i> Only the admin team can see your answers. Your managers and reviewer cannot.</span>
        </div>
    </div>

    <form id="afForm" novalidate>
        <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">

        <div class="af-q">
            <div class="af-label">Did you have an appraisal discussion with your manager for this goal sheet?</div>
            <div class="af-opts" role="radiogroup">
                <input type="radio" class="btn-check" name="discussion_held" id="af_held_yes" value="yes" autocomplete="off">
                <label class="btn af-btn" for="af_held_yes">Yes</label>
                <input type="radio" class="btn-check" name="discussion_held" id="af_held_no" value="no" autocomplete="off">
                <label class="btn af-btn" for="af_held_no">No, it didn't happen</label>
            </div>
        </div>

        <div id="afDetails" class="af-hide">
            <div class="af-q af-rate">
                <div class="af-label"><?= $h($afQuestions['overall_rating']) ?></div>
                <div class="af-opts" role="radiogroup">
                    <?php foreach ($afRatings as $v => $t): ?>
                        <input type="radio" class="btn-check" name="overall_rating" id="af_rate_<?= $v ?>" value="<?= $v ?>" autocomplete="off">
                        <label class="btn af-btn" for="af_rate_<?= $v ?>"><b><?= $v ?></b><span><?= $h($t) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?= $afChoice('explained', $afQuestions['explained']) ?>
            <?= $afChoice('guidance', $afQuestions['guidance']) ?>
            <?= $afChoice('heard', $afQuestions['heard']) ?>
        </div>

        <div class="af-q">
            <label class="af-label" for="afComments" id="afCommentsLabel">Anything else you'd like to share about the discussion? <span class="text-muted fw-normal">(optional)</span></label>
            <textarea class="form-control" name="comments" id="afComments" rows="3" maxlength="2000" placeholder="What went well, what could be better..."></textarea>
        </div>

        <div class="af-foot">
            <div class="af-err" id="afError" role="alert"></div>
            <button type="submit" class="btn btn-primary px-4" id="afSubmit"><i class="bi bi-send"></i> Submit and view my IPF</button>
        </div>
    </form>
</div>

<script>
(function() {
    const form = document.getElementById('afForm');
    if (!form) return;
    const details = document.getElementById('afDetails'), err = document.getElementById('afError'), btn = document.getElementById('afSubmit');
    const label = document.getElementById('afCommentsLabel');
    const val = n => (form.querySelector('input[name="' + n + '"]:checked') || {}).value || '';

    form.querySelectorAll('input[name="discussion_held"]').forEach(r => r.addEventListener('change', () => {
        const held = val('discussion_held') === 'yes';
        details.classList.toggle('af-hide', !held);
        label.innerHTML = held
            ? 'Anything else you\'d like to share about the discussion? <span class="text-muted fw-normal">(optional)</span>'
            : 'Please tell us what happened <span class="text-muted fw-normal">(optional)</span>';
        err.textContent = '';
    }));
    form.addEventListener('change', () => { err.textContent = ''; });

    form.addEventListener('submit', async e => {
        e.preventDefault();
        err.textContent = '';
        const held = val('discussion_held');
        if (!held) { err.textContent = 'Please tell us whether the appraisal discussion took place.'; return; }
        if (held === 'yes' && ['overall_rating', 'explained', 'guidance', 'heard'].some(n => !val(n))) {
            err.textContent = 'Please answer all the questions.'; return;
        }
        const old = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Submitting...';
        try {
            const res = await fetch('appraisal_feedback_save.php', { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'fetch' } });
            const d = await res.json().catch(() => ({}));
            if (d.success) { location.reload(); return; }
            err.textContent = d.message || 'Could not save your feedback. Please try again.';
        } catch (x) {
            err.textContent = 'Could not reach the server. Please check your connection and try again.';
        }
        btn.disabled = false;
        btn.innerHTML = old;
    });
})();
</script>
