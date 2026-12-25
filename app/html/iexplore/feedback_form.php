<?php
/**
 * Feedback form shown to a candidate after an exam (exam.php) and on the analysis page (exam_analysis.php).
 * fb_render($userExamId, $existing) prints the form; it saves through save-feedback.php.
 */
require_once __DIR__ . '/../../util/iexplore_media.php';

if (!function_exists('fb_load')) {
    /** The saved feedback for an attempt, or null. */
    function fb_load($con, $userExamId): ?array
    {
        if (!qb_has_table($con, 'test_exam_feedback')) return null;
        $r = pg_query_params($con, "SELECT rating, difficulty, issues, comments, updated_at FROM test_exam_feedback WHERE user_exam_id = $1", [(int) $userExamId]);
        $row = $r ? pg_fetch_assoc($r) : null;
        if (!$row) return null;
        $row['issues'] = $row['issues'] === '{}' || $row['issues'] === null ? [] : str_getcsv(trim($row['issues'], '{}'));
        return $row;
    }

    function fb_render($userExamId, ?array $existing = null, string $intro = 'How was this exam?', ?string $button = null)
    {
        $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        // Feedback is final once sent: show it read-only
        if ($existing) {
            $r = (int) $existing['rating'];
            ?>
            <div class="fbx-done" style="max-width:560px;margin:0 auto;text-align:left">
                <div style="font-weight:600;margin-bottom:4px">Your feedback</div>
                <div style="font-size:1.5rem;color:#f5a623;letter-spacing:2px" title="<?= $r ?> of 5"><?= str_repeat('★', $r) ?><span style="color:#d0d5dd"><?= str_repeat('★', 5 - $r) ?></span></div>
                <?php if (!empty($existing['difficulty']) && isset(FB_DIFFICULTY[$existing['difficulty']])): ?><div class="small mt-1">Difficulty: <b><?= $e(FB_DIFFICULTY[$existing['difficulty']]) ?></b></div><?php endif; ?>
                <?php if (!empty($existing['issues'])): ?><div class="small mt-1">Problems: <?= $e(implode(' · ', array_map(fn($k) => FB_ISSUES[$k] ?? $k, (array) $existing['issues']))) ?></div><?php endif; ?>
                <?php if (!empty($existing['comments'])): ?><div class="small mt-2" style="border-left:3px solid #d0d5dd;padding:2px 10px;white-space:pre-line"><?= $e($existing['comments']) ?></div><?php endif; ?>
                <div class="small text-muted mt-2">Sent on <?= $e(date('d M Y', strtotime($existing['updated_at']))) ?>. Feedback cannot be changed after it is sent. Thank you!</div>
            </div>
            <?php
            return;
        }
        $rating = 0;
        $diff = (string) ($existing['difficulty'] ?? '');
        $issues = (array) ($existing['issues'] ?? []);
        ?>
        <style>
            .fbx { text-align: left; max-width: 560px; margin: 0 auto; }
            .fbx .stars { display: flex; gap: 4px; flex-direction: row-reverse; justify-content: flex-end; }
            .fbx .stars input { display: none; }
            .fbx .stars label { font-size: 2rem; line-height: 1; color: #d0d5dd; cursor: pointer; margin: 0; }
            .fbx .stars input:checked ~ label, .fbx .stars label:hover, .fbx .stars label:hover ~ label { color: #f5a623; }
            .fbx .chips { display: flex; flex-wrap: wrap; gap: 6px; }
            .fbx .chips label { border: 1px solid #d0d5dd; border-radius: 20px; padding: 4px 12px; font-size: .88rem; cursor: pointer; margin: 0; user-select: none; }
            .fbx .chips input { display: none; }
            .fbx .chips label:has(input:checked) { border-color: #2f6fed; background: #eef3ff; color: #1d4ab0; font-weight: 600; }
            .fbx .lbl { font-weight: 600; font-size: .92rem; margin: 14px 0 6px; }
            .fbx .rate-word { font-size: .85rem; color: #6b7280; min-height: 1.2em; }
        </style>
        <form class="fbx" id="fbForm" data-attempt="<?= (int) $userExamId ?>" autocomplete="off">
            <div class="lbl" style="margin-top:0"><?= $e($intro) ?></div>
            <div class="stars" role="radiogroup" aria-label="Rating">
                <?php for ($i = 5; $i >= 1; $i--): ?>
                    <input type="radio" name="rating" id="fbr<?= $i ?>" value="<?= $i ?>" <?= $rating === $i ? 'checked' : '' ?>><label for="fbr<?= $i ?>" title="<?= $i ?> of 5">★</label>
                <?php endfor; ?>
            </div>
            <div class="rate-word" id="fbWord"></div>

            <div class="lbl">How difficult was it?</div>
            <div class="chips">
                <?php foreach (FB_DIFFICULTY as $k => $lab): ?><label><input type="radio" name="difficulty" value="<?= $k ?>" <?= $diff === $k ? 'checked' : '' ?>><?= $e($lab) ?></label><?php endforeach; ?>
            </div>

            <div class="lbl">Anything that went wrong? <span class="text-muted fw-normal small">(tick all that apply)</span></div>
            <div class="chips">
                <?php foreach (FB_ISSUES as $k => $lab): ?><label><input type="checkbox" name="issues" value="<?= $k ?>" <?= in_array($k, $issues, true) ? 'checked' : '' ?>><?= $e($lab) ?></label><?php endforeach; ?>
            </div>

            <div class="lbl">Anything else you want to tell us? <span class="text-muted fw-normal small">(optional)</span></div>
            <textarea class="form-control" name="comments" rows="3" maxlength="1000" placeholder="For example, which question was unclear"><?= $e($existing['comments'] ?? '') ?></textarea>

            <div class="d-flex gap-2 align-items-center mt-3">
                <button type="submit" class="btn btn-primary" id="fbSend"><?= $e($button ?? 'Send feedback') ?></button>
                <span class="small" id="fbMsg"></span>
            </div>
        </form>
        <script>
            (function() {
                const f = document.getElementById('fbForm');
                if (!f) return;
                const words = ['', 'Poor', 'Not good', 'Okay', 'Good', 'Excellent'];
                const word = () => { const r = f.querySelector('[name=rating]:checked'); document.getElementById('fbWord').textContent = r ? words[r.value] : 'Tap a star to rate'; };
                f.addEventListener('change', word);
                word();
                f.addEventListener('submit', async ev => {
                    ev.preventDefault();
                    const msg = document.getElementById('fbMsg'), btn = document.getElementById('fbSend');
                    const r = f.querySelector('[name=rating]:checked');
                    if (!r) { msg.className = 'small text-danger'; msg.textContent = 'Please choose a star rating.'; return; }
                    const d = f.querySelector('[name=difficulty]:checked');
                    btn.disabled = true;
                    msg.className = 'small text-muted';
                    msg.textContent = 'Sending…';
                    try {
                        const res = await fetch('save-feedback.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                user_exam_id: +f.dataset.attempt,
                                rating: +r.value,
                                difficulty: d ? d.value : '',
                                issues: [...f.querySelectorAll('[name=issues]:checked')].map(i => i.value),
                                comments: f.querySelector('[name=comments]').value
                            })
                        });
                        const out = await res.json();
                        if (!out.ok) throw new Error(out.error || 'Could not send.');
                        msg.className = 'small text-success';
                        msg.textContent = 'Thank you! Your feedback was saved.';
                        f.querySelectorAll('input, textarea').forEach(i => i.disabled = true);
                        f.dispatchEvent(new CustomEvent('fb:saved'));
                    } catch (e) {
                        msg.className = 'small text-danger';
                        msg.textContent = e.message || 'Could not send. Please try again.';
                    }
                    if (!f.querySelector('textarea').disabled) btn.disabled = false;
                });
            })();
        </script>
        <?php
    }
}
