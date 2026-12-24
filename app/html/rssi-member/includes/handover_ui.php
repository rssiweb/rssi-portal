<?php
/**
 * Shared look + behaviour for onboarding.php and exit.php
 * (associate lookup, profile header, status strip, camera photo, two OTPs, submit).
 */

if (!function_exists('hv_ip')) {
    function hv_ip(): string
    {
        if (!empty($_SERVER['HTTP_CLIENT_IP']) && filter_var($_SERVER['HTTP_CLIENT_IP'], FILTER_VALIDATE_IP)) return $_SERVER['HTTP_CLIENT_IP'];
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }

    function hv_e($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }

    /** Text that was saved HTML-escaped, decoded once so it shows (and edits) normally. */
    function hv_plain($v): string
    {
        return html_entity_decode((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }

    function hv_dt($v, string $f = 'd M Y, g:i a'): string
    {
        return $v ? date($f, strtotime($v)) : '';
    }

    /** Value for <input type="datetime-local"> */
    function hv_local($v): string
    {
        return $v ? date('Y-m-d\TH:i', strtotime($v)) : '';
    }

    /** Google Drive file id from any of its link styles */
    function hv_drive_id($url): ?string
    {
        return preg_match('#/d/([A-Za-z0-9_-]{10,})#', (string)$url, $m) || preg_match('#[?&]id=([A-Za-z0-9_-]{10,})#', (string)$url, $m) ? $m[1] : null;
    }

    /** Turn a captured base64 photo into a Drive upload. Returns the link or null. */
    function hv_upload_photo(string $b64, string $prefix, string $who, string $folder): ?string
    {
        if ($b64 === '' || $b64 === 'data:,') return null;
        if (strpos($b64, ',') !== false) $b64 = explode(',', $b64, 2)[1];
        $data = base64_decode($b64, true);
        if ($data === false || !@getimagesizefromstring($data)) return null;
        $tmp = tempnam(sys_get_temp_dir(), $prefix);
        file_put_contents($tmp, $data);
        $name = $prefix . $who . '_' . time();
        $link = uploadeToDrive(['name' => $name . '.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], $folder, $name);
        @unlink($tmp);
        return $link ?: null;
    }

    function hv_css(): void
    { ?>
        <style>
            .hv-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 18px 20px; margin-bottom: 16px; }
            .hv-look { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
            .hv-look .form-control { width: 260px; }
            .hv-prof { display: flex; gap: 18px; align-items: center; flex-wrap: wrap; }
            .hv-prof img, .hv-prof .ph { width: 84px; height: 84px; border-radius: 50%; object-fit: cover; background: var(--rm-soft); border: 1px solid var(--rm-line); flex: none; display: flex; align-items: center; justify-content: center; color: #9aa5b5; font-size: 1.6rem; font-weight: 700; }
            .hv-prof h2 { font-size: 1.25rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
            .hv-facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 6px 22px; margin-top: 8px; font-size: .88rem; }
            .hv-facts span { display: block; font-size: .72rem; color: var(--rm-sub); text-transform: uppercase; letter-spacing: .03em; }
            .hv-steps { display: flex; gap: 0; margin: 0 0 16px; flex-wrap: wrap; }
            .hv-step { flex: 1; min-width: 180px; display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; background: #fff; border: 1px solid var(--rm-line); }
            .hv-step:first-child { border-radius: var(--rm-radius) 0 0 var(--rm-radius); }
            .hv-step:last-child { border-radius: 0 var(--rm-radius) var(--rm-radius) 0; }
            .hv-step + .hv-step { border-left: 0; }
            .hv-step i { font-size: 1.15rem; color: #c3cfe2; margin-top: 1px; }
            .hv-step.done i { color: var(--rm-ok); }
            .hv-step b { display: block; font-size: .88rem; }
            .hv-sec { display: flex; gap: 10px; align-items: center; margin: 0 0 12px; font-weight: 650; }
            .hv-sec .n { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-size: .8rem; display: flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
            .hv-cam { display: flex; gap: 16px; align-items: flex-start; flex-wrap: wrap; }
            .hv-frame { width: 260px; height: 195px; border-radius: 12px; background: var(--rm-soft); border: 1px dashed #cbd5e1; display: flex; align-items: center; justify-content: center; overflow: hidden; color: var(--rm-sub); font-size: .85rem; text-align: center; }
            .hv-frame img, .hv-frame video { width: 100%; height: 100%; object-fit: cover; }
            .hv-otp { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
            @media (max-width: 767px) { .hv-otp { grid-template-columns: 1fr; } }
            .hv-otp .box { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; }
            .hv-otp .box .form-control { letter-spacing: .25em; font-variant-numeric: tabular-nums; }
            .hv-checks { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
            @media (max-width: 767px) { .hv-checks { grid-template-columns: 1fr; } }
            .hv-check { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px 12px; margin: 0; cursor: pointer; font-size: .9rem; }
            .hv-check:has(input:checked) { border-color: #b7dfc3; background: #f3fbf5; }
            .hv-check small { display: block; color: var(--rm-sub); font-size: .78rem; margin-top: 2px; }
            .hv-actions { display: flex; justify-content: flex-end; gap: 10px; align-items: center; }
            fieldset[disabled] .hv-hide-done { display: none !important; }
            .hv-req { color: #dc2626; margin-left: 2px; }
        </style>
    <?php }

    /** Search box for an associate number */
    function hv_lookup(string $value, string $hint): void
    { ?>
        <form method="get" class="hv-card hv-look">
            <label class="fw-semibold me-1" for="associate-number">Associate</label>
            <input type="text" class="form-control" id="associate-number" name="associate-number" value="<?= hv_e($value) ?>" placeholder="Associate number" autocomplete="off" required>
            <button class="btn btn-primary"><i class="bi bi-search"></i> Find</button>
            <span class="rm-meta ms-2"><?= hv_e($hint) ?></span>
        </form>
    <?php }

    /** A calm "can't continue" card instead of the old blocking pop-up */
    function hv_blocked(string $title, string $text, string $icon = 'bi-lock'): void
    { ?>
        <div class="hv-card rm-empty"><i class="bi <?= $icon ?>"></i><div class="fw-semibold text-body mb-1"><?= hv_e($title) ?></div><?= hv_e($text) ?></div>
    <?php }

    /** Profile header. $facts: label => value. $right: extra html (buttons). */
    function hv_profile(array $a, array $facts, string $right = ''): void
    {
        $active = ($a['filterstatus'] ?? '') === 'Active';
        $ini = strtoupper(mb_substr((string)$a['fullname'], 0, 1)); ?>
        <div class="hv-card">
            <div class="hv-prof">
                <?php if (!empty($a['photo'])): ?><img src="<?= hv_e($a['photo']) ?>" alt="" onerror="this.outerHTML='<div class=&quot;ph&quot;><?= hv_e($ini) ?></div>'"><?php else: ?><div class="ph"><?= hv_e($ini) ?></div><?php endif; ?>
                <div class="flex-grow-1">
                    <h2><?= hv_e($a['fullname']) ?> <span class="rm-pill <?= $active ? 'ok' : 'muted' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></h2>
                    <div class="hv-facts"><?php foreach ($facts as $k => $v): ?><div><span><?= hv_e($k) ?></span><?= hv_e($v !== '' && $v !== null ? $v : '—') ?></div><?php endforeach; ?></div>
                </div>
                <?php if ($right): ?><div><?= $right ?></div><?php endif; ?>
            </div>
        </div>
    <?php }

    /** Started → completed strip */
    function hv_status(string $what, ?string $initOn, ?string $initBy, ?string $subOn, ?string $subBy, ?string $ip): void
    { ?>
        <div class="hv-steps">
            <div class="hv-step <?= $initOn ? 'done' : '' ?>"><i class="bi <?= $initOn ? 'bi-check-circle-fill' : 'bi-circle' ?>"></i><div><b><?= hv_e($what) ?> started</b><span class="rm-meta"><?= $initOn ? hv_e(hv_dt($initOn)) . ' · ' . hv_e($initBy) : 'Not started yet' ?></span></div></div>
            <div class="hv-step <?= $subOn ? 'done' : '' ?>"><i class="bi <?= $subOn ? 'bi-check-circle-fill' : 'bi-circle' ?>"></i><div><b><?= hv_e($what) ?> completed</b><span class="rm-meta"><?= $subOn ? hv_e(hv_dt($subOn)) . ' · ' . hv_e($subBy) . ($ip ? ' · IP ' . hv_e($ip) : '') : 'Waiting for the form below' ?></span></div></div>
        </div>
    <?php }

    /** Step 1: camera. $existing: current saved photo url (or '') */
    function hv_photo(int $n, string $title, string $existing): void
    { ?>
        <div class="hv-card">
            <div class="hv-sec"><span class="n"><?= $n ?></span><?= hv_e($title) ?><span class="hv-req">*</span></div>
            <input type="hidden" id="photo_base64" name="photo_base64" value="">
            <div class="hv-cam">
                <div class="hv-frame" id="hv-frame" data-has="<?= $existing !== '' ? '1' : '0' ?>">
                    <?php if ($existing !== ''): ?><img id="photo-preview" src="<?= hv_e($existing) ?>" alt="Saved photo"><?php else: ?><span id="hv-empty"><i class="bi bi-camera fs-3 d-block mb-1"></i>No photo yet</span><img id="photo-preview" class="d-none" alt="Captured photo"><?php endif; ?>
                    <video id="video-preview" class="d-none" playsinline muted></video>
                </div>
                <div class="hv-hide-done">
                    <p class="rm-meta mb-2">Take a clear photo of the associate at the centre.<br>It is saved with this record.</p>
                    <button type="button" class="btn btn-light" id="hv-start"><i class="bi bi-camera-video"></i> <?= $existing !== '' ? 'Retake photo' : 'Start camera' ?></button>
                    <button type="button" class="btn btn-primary d-none" id="capture-btn"><i class="bi bi-camera"></i> Capture</button>
                </div>
            </div>
            <canvas id="canvas-preview" class="d-none"></canvas>
        </div>
    <?php }

    /** OTP step */
    function hv_otps(int $n, string $assocEmail): void
    { ?>
        <div class="hv-card">
            <div class="hv-sec"><span class="n"><?= $n ?></span>Verify with two OTPs</div>
            <div class="hv-otp">
                <div class="box">
                    <label class="form-label" for="otp-associate">OTP from the associate<span class="hv-req">*</span></label>
                    <div class="input-group">
                        <input type="password" class="form-control" id="otp-associate" name="otp-associate" placeholder="••••••" inputmode="numeric" autocomplete="one-time-password" required>
                        <button class="btn btn-light hv-hide-done" type="button" id="submit_gen_otp_associate">Send OTP</button>
                    </div>
                    <div class="form-text">Sent to <?= hv_e($assocEmail ?: 'their registered email') ?>.</div>
                </div>
                <div class="box">
                    <label class="form-label" for="otp-center-incharge">OTP from the centre in-charge<span class="hv-req">*</span></label>
                    <div class="input-group">
                        <input type="password" class="form-control" id="otp-center-incharge" name="otp-center-incharge" placeholder="••••••" inputmode="numeric" autocomplete="one-time-password" required>
                        <button class="btn btn-light hv-hide-done" type="button" id="submit_gen_otp_centr">Send OTP</button>
                    </div>
                    <div class="form-text">Sent to your email (you are signing as the in-charge).</div>
                </div>
            </div>
        </div>
    <?php }

    /**
     * Camera, OTP sending and AJAX submit.
     * $c: form (id), endpoint, otpA / otpC (names of the hidden OTP forms), done (success message)
     */
    function hv_js(array $c): void
    { ?>
        <script src="../assets_new/js/camera-compressor-100kb.js"></script>
        <script>
            (function () {
                const C = <?= json_encode($c) ?>;
                const q = (s) => document.querySelector(s);
                const form = document.getElementById(C.form);
                if (!form) return;
                let stream = null, captured = false;
                const video = q('#video-preview'), canvas = q('#canvas-preview'), img = q('#photo-preview'), cap = q('#capture-btn');

                q('#hv-start') && q('#hv-start').addEventListener('click', async () => {
                    try {
                        stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                        video.srcObject = stream; await video.play();
                        video.classList.remove('d-none'); img.classList.add('d-none'); q('#hv-empty') && q('#hv-empty').classList.add('d-none');
                        cap.classList.remove('d-none');
                    } catch (e) { alert('Could not open the camera. Please allow camera access in the browser.'); }
                });
                cap && cap.addEventListener('click', async () => {
                    canvas.width = video.videoWidth; canvas.height = video.videoHeight;
                    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                    const raw = canvas.toDataURL('image/png');
                    if (stream) stream.getTracks().forEach(t => t.stop());
                    video.classList.add('d-none'); cap.classList.add('d-none');
                    let out = raw;
                    try { if (typeof compressCameraPhoto === 'function') out = (await compressCameraPhoto(raw)).base64; } catch (e) { }
                    q('#photo_base64').value = out; img.src = out; img.classList.remove('d-none');
                    captured = true; q('#hv-start').innerHTML = '<i class="bi bi-camera-video"></i> Retake photo';
                });

                function sendOtp(btn, formName, who) {
                    btn.addEventListener('click', async () => {
                        if (!confirm('Send an OTP to ' + who + '?')) return;
                        const old = btn.textContent; btn.disabled = true; btn.textContent = 'Sending…';
                        try {
                            const r = await fetch('payment-api.php', { method: 'POST', body: new FormData(document.forms[formName]) });
                            const t = (await r.text()).trim();
                            if (t === 'success') { btn.textContent = 'Sent ✓'; setTimeout(() => { btn.textContent = 'Resend'; btn.disabled = false; }, 30000); return; }
                            alert('Could not send the OTP. Please try again or contact support.');
                        } catch (e) { alert('Could not send the OTP. Please check the connection.'); }
                        btn.textContent = old; btn.disabled = false;
                    });
                }
                q('#submit_gen_otp_associate') && sendOtp(q('#submit_gen_otp_associate'), C.otpA, 'the associate');
                q('#submit_gen_otp_centr') && sendOtp(q('#submit_gen_otp_centr'), C.otpC, 'you (centre in-charge)');

                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    if (!captured && !q('#photo_base64').value && q('#hv-frame').dataset.has !== '1') { alert('Please take the photo first.'); q('#hv-start').focus(); return; }
                    const btn = q('#submitButton'), label = btn.innerHTML;
                    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                    try {
                        const r = await fetch(C.endpoint, { method: 'POST', body: new FormData(form) });
                        const t = await r.text();
                        if (t.includes('cmdtuples=1')) { alert(C.done); location.href = C.endpoint + '?associate-number=' + encodeURIComponent(form.querySelector('[name=otp_initiatedfor_main]').value); return; }
                        if (t.includes('auth_failed_dialog')) alert('One of the OTPs is wrong or has expired. Please check and try again.');
                        else if (t.includes('not_allowed')) alert('Only Admins and Offline Managers can submit this form.');
                        else if (t.includes('already_done')) alert('This form was already submitted.');
                        else alert('Something went wrong. Please try again.');
                    } catch (err) { alert('Could not reach the server. Please try again.'); }
                    btn.disabled = false; btn.innerHTML = label;
                });
            })();
        </script>
    <?php }
}
