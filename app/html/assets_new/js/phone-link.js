/*
 * Portal copy of rssi.in/js/phone-link.js (used by rssi-member/reimbursement.php).
 * Same behaviour; the phone page lives on the website (www.rssi.in/phone-upload), the API here on login.rssi.in.
 * Extra options: api, phonePage; a slot with multi: true keeps its button (many files, e.g. one per bill).
 *
 * "Use phone" uploads for website forms (admission.html, signup.html).
 * A button next to a file field shows a QR code; the phone opens rssi.in/phone-upload, takes the photo,
 * and the file appears in the form here within a few seconds (login.rssi.in/api/phone_upload.php).
 * "Check now" asks straight away. On a phone the buttons are hidden: there the normal file field opens the camera.
 *
 *   PhoneLink.init({
 *       purpose: 'signup',                                     // which documents the phone page offers (phone_upload.php)
 *       slots: {
 *           'applicant-photo': { label: 'Your photo', input: 'applicant-photo' },         // file goes into <input id=...>
 *           'aadhar-front':    { label: 'Aadhaar – front', onFile: (file) => ..., button: false },  // handled by the page
 *       },
 *   });
 * Any element with class "pl-btn" and data-slot="..." also opens the QR code.
 */
(function () {
    'use strict';
    const LOCAL = ['localhost', '127.0.0.1'].includes(location.hostname);
    let API = (LOCAL ? location.origin + '/api' : 'https://login.rssi.in/api') + '/phone_upload.php';
    let PHONE_PAGE = LOCAL ? 'http://localhost/phone-upload' : 'https://www.rssi.in/phone-upload';
    const QR_LIB = 'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js';
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    let cfg = { purpose: 'admission', slots: {} };
    const st = { token: null, expires: 0, timer: null, tick: null, modal: null, busy: false, slot: '' };
    let qrLoaded = null;
    const loadQr = () => qrLoaded || (qrLoaded = new Promise((res, rej) => {
        const s = document.createElement('script');
        s.src = QR_LIB; s.onload = res; s.onerror = () => { qrLoaded = null; rej(new Error('QR library')); };
        document.head.appendChild(s);
    }));

    const onPhone = () => window.matchMedia('(pointer: coarse)').matches && window.innerWidth < 768;

    function setInputFile(input, file) {
        const dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function addStyles() {
        const css = `
        .pl-row{display:flex;gap:8px;align-items:center}
        .pl-row .form-control{flex:1;min-width:0}
        .pl-btn{white-space:nowrap}
        .pl-btn.got{border-color:#198754!important;color:#198754!important}
        .pl-flash{background-color:#e9f7ef!important;box-shadow:0 0 0 .15rem rgba(25,135,84,.3)!important}
        .pl-qr svg{width:230px;height:230px}
        .pl-recv li{padding:4px 0;border-top:1px solid #eee}
        .pl-on-phone .pl-btn{display:none!important}`;
        const s = document.createElement('style');
        s.textContent = css;
        document.head.appendChild(s);
    }

    function buildModal() {
        const m = document.createElement('div');
        m.className = 'modal fade'; m.id = 'plModal'; m.tabIndex = -1;
        m.innerHTML = `
          <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-phone"></i> Upload from your phone</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
              </div>
              <div class="modal-body text-center">
                <p class="mb-2" id="plIntro">Scan this QR code with your phone's camera, then take or choose the photos on the phone.</p>
                <div id="plQr" class="pl-qr"><div class="spinner-border text-secondary"></div></div>
                <div class="small text-muted mt-2" id="plQrTime"></div>
                <div class="mt-2" id="plQrFor"></div>
                <ul class="pl-recv list-unstyled text-start mt-3 mb-0" id="plRecv"></ul>
              </div>
              <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="plNewQr"><i class="bi bi-arrow-repeat"></i> New QR code</button>
                <div>
                  <button type="button" class="btn btn-outline-primary btn-sm" id="plSync"><i class="bi bi-arrow-down-circle"></i> Check now</button>
                  <button type="button" class="btn btn-primary btn-sm" data-bs-dismiss="modal">Done</button>
                </div>
              </div>
            </div>
          </div>`;
        document.body.appendChild(m);
        st.modal = new bootstrap.Modal(m);
        $('plSync').addEventListener('click', () => poll(true));
        $('plNewQr').addEventListener('click', () => start(true));
    }

    async function start(force) {
        if (!force && st.token && Date.now() < st.expires - 60000) { drawQr(); return; }
        $('plQr').innerHTML = '<div class="spinner-border text-secondary"></div>';
        $('plQrTime').textContent = '';
        try {
            const fd = new FormData();
            fd.append('purpose', cfg.purpose);
            const j = await (await fetch(API + '?action=create', { method: 'POST', body: fd })).json();
            if (!j.success) throw new Error(j.message || 'Could not start');
            st.token = j.token;
            st.expires = Date.now() + (j.minutes || 20) * 60000;
            drawQr();
            clearInterval(st.timer);
            st.timer = setInterval(() => poll(false), 2500);
        } catch (e) {
            $('plQr').innerHTML = `<div class="text-danger small">${esc(e.message || 'Could not start')}. Please try again.</div>`;
        }
    }

    async function drawQr() {
        const link = `${PHONE_PAGE}?t=${st.token}${st.slot ? '&s=' + encodeURIComponent(st.slot) : ''}`;
        try {
            await loadQr();
            const q = window.qrcode(0, 'M'); q.addData(link); q.make();
            $('plQr').innerHTML = q.createSvgTag({ cellSize: 5, margin: 2, scalable: true }) +
                `<a class="small d-block mt-1 text-break" href="${esc(link)}" target="_blank" rel="noopener">Can't scan? Open this link on the phone</a>`;
        } catch (e) {
            $('plQr').innerHTML = `<div class="small">Open this link on your phone:<br><a href="${esc(link)}" class="text-break">${esc(link)}</a></div>`;
        }
        clearInterval(st.tick);
        const tick = () => {
            const left = Math.max(0, st.expires - Date.now());
            $('plQrTime').textContent = left ? `This QR code works for ${Math.floor(left / 60000)}:${String(Math.floor(left / 1000) % 60).padStart(2, '0')} more minutes.` : 'This QR code has expired – click "New QR code".';
            if (!left) { clearInterval(st.tick); clearInterval(st.timer); }
        };
        tick(); st.tick = setInterval(tick, 1000);
    }

    async function poll(manual) {
        if (!st.token || st.busy) return;
        if (Date.now() > st.expires) { clearInterval(st.timer); return; }
        st.busy = true;
        if (manual) $('plSync').disabled = true;
        try {
            const j = await (await fetch(`${API}?action=poll&t=${st.token}`, { cache: 'no-store' })).json();
            if (!j.success) { if (j.expired) clearInterval(st.timer); return; }
            for (const f of j.files) {
                const b = await fetch(`${API}?action=fetch&t=${st.token}&id=${f.id}`, { cache: 'no-store' });
                if (!b.ok) continue;
                const blob = await b.blob();
                await receive(f.slot, new File([blob], f.filename || f.slot, { type: f.mime || blob.type }));
            }
            if (manual && !j.files.length) note('Nothing new from the phone yet.', 'text-muted');
        } catch (e) {
            if (manual) note('Could not check right now. Please try again.', 'text-danger');
        } finally {
            st.busy = false;
            if (manual) $('plSync').disabled = false;
        }
    }

    function note(html, cls) {
        const li = document.createElement('li');
        li.className = 'small ' + (cls || '');
        li.innerHTML = html;
        $('plRecv').prepend(li);
        if (cls === 'text-muted') setTimeout(() => li.remove(), 3000);
    }

    async function receive(slot, file) {
        const s = cfg.slots[slot];
        if (!s) return;
        if (s.onFile) await s.onFile(file);
        else {
            const inp = $(s.input);
            if (!inp) return;
            setInputFile(inp, file);
            inp.classList.add('pl-flash');
            setTimeout(() => inp.classList.remove('pl-flash'), 4000);
        }
        note(`<i class="bi bi-check-circle-fill text-success"></i> <b>${esc(s.label || slot)}</b> received and added to the form.`);
        if (!s.multi) document.querySelectorAll(`.pl-btn[data-slot="${slot}"]`).forEach((b) => { b.classList.add('got'); b.innerHTML = '<i class="bi bi-check2"></i> From phone'; });
    }

    function open(slot) {
        st.slot = slot || '';
        const s = cfg.slots[slot];
        $('plQrFor').innerHTML = s && s.multi ? (s.intro || '') : (s ? `Start with: <b>${esc(s.label)}</b> – you can send the other documents from the same page.` : '');
        st.modal.show();
        start(false);
    }

    function init(options) {
        cfg = Object.assign({ purpose: 'admission', slots: {} }, options || {});
        if (cfg.api) API = cfg.api;
        if (cfg.phonePage) PHONE_PAGE = cfg.phonePage;
        const go = () => {
            addStyles();
            if (onPhone()) document.documentElement.classList.add('pl-on-phone');
            Object.entries(cfg.slots).forEach(([slot, s]) => {
                if (!s.input || s.button === false) return;
                const inp = $(s.input);
                if (!inp) return;
                const wrap = document.createElement('div');
                wrap.className = 'pl-row';
                inp.parentNode.insertBefore(wrap, inp);
                wrap.appendChild(inp);
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'btn btn-outline-secondary pl-btn'; b.dataset.slot = slot;
                b.innerHTML = '<i class="bi bi-phone"></i> Use phone';
                wrap.appendChild(b);
            });
            document.addEventListener('click', (e) => {
                const b = e.target.closest('.pl-btn');
                if (b) open(b.dataset.slot);
            });
            buildModal();
        };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
    }

    window.PhoneLink = { init };
})();
