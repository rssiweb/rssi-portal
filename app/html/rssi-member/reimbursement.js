/*
 * reimbursement.php – claim form: several bills per claim, documents per bill, bill reading (reimbursement_ocr.php),
 * running total, duplicate check, review and submit. Settings come from window.RB (reimbursement_config.php).
 */
(function () {
    'use strict';
    const CFG = window.RB || { heads: [], mediTypes: [], maxBills: 20, maxFiles: 5, maxMb: 10, today: '' };
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '₹' + (Number(n) || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtDate = (d) => { if (!d) return ''; const [y, m, dd] = d.split('-'); return `${dd}/${m}/${y}`; };
    const kb = (b) => b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

    let seq = 0;
    const bills = [];
    let submitted = false;
    const type = () => (document.querySelector('input[name="type"]:checked') || {}).value || 'Reimbursement';
    const heads = () => (type() === 'Mediclaim' ? CFG.mediTypes : CFG.heads);

    // ---------------------------------------------------------------- files
    function loadImage(file) {
        return new Promise((res, rej) => { const u = URL.createObjectURL(file); const i = new Image(); i.onload = () => { URL.revokeObjectURL(u); res(i); }; i.onerror = () => { URL.revokeObjectURL(u); rej(); }; i.src = u; });
    }
    /** Photos are made smaller before upload (still clear enough to read): longest side 1800 px */
    async function prepare(file) {
        if (!file.type.startsWith('image/') || file.type === 'image/gif') return file;
        try {
            const img = await loadImage(file);
            const k = Math.min(1, 1800 / Math.max(img.naturalWidth, img.naturalHeight));
            if (k === 1 && file.size < 700 * 1024 && file.type === 'image/jpeg') return file;
            const c = document.createElement('canvas');
            c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
            const ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); ctx.drawImage(img, 0, 0, c.width, c.height);
            const blob = await new Promise((r) => c.toBlob(r, 'image/jpeg', 0.82));
            if (!blob || blob.size >= file.size) return file;
            return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
        } catch (e) { return file; }
    }
    function checkFile(f) {
        if (!/^image\//.test(f.type) && f.type !== 'application/pdf') return `"${f.name}" is not a photo or PDF.`;
        if (f.size > CFG.maxMb * 1048576) return `"${f.name}" is larger than ${CFG.maxMb} MB.`;
        return '';
    }

    // ---------------------------------------------------------------- bill cards
    function headOptions(sel) {
        return `<option value="">Select</option>` + heads().map((x) => `<option ${x === sel ? 'selected' : ''}>${esc(x)}</option>`).join('');
    }
    function addBill(files, focus) {
        if (bills.length >= CFG.maxBills) { Swal.fire({ icon: 'info', title: `At most ${CFG.maxBills} bills per claim`, text: 'Please submit this claim and add the rest in a new claim.' }); return null; }
        const b = { id: ++seq, files: [], ocr: null, auto: {}, reading: false };
        const el = document.createElement('div');
        el.className = 'bill'; el.dataset.id = b.id;
        el.innerHTML = `
            <div class="bill-top"><span class="t">Bill <span class="no"></span></span><span class="text-muted small vendor"></span>
                <span class="amt">₹0.00</span><button type="button" class="x" title="Remove this bill" aria-label="Remove this bill">&times;</button></div>
            <div class="row g-2">
                <div class="col-sm-6"><label class="l"><span class="hl">${type() === 'Mediclaim' ? 'Bill type' : 'Claim head'}</span> <span class="req">*</span></label>
                    <select class="form-select" data-f="head">${headOptions('')}</select></div>
                <div class="col-sm-6"><label class="l">Amount (₹) <span class="req">*</span></label>
                    <input class="form-control" data-f="amount" type="number" min="0.01" step="0.01" inputmode="decimal" placeholder="0.00"></div>
                <div class="col-sm-6"><label class="l">Bill / invoice no. <span class="req">*</span></label>
                    <input class="form-control" data-f="bill_no" maxlength="60" placeholder="As printed on the bill"></div>
                <div class="col-sm-6"><label class="l">Bill date <span class="opt">optional</span></label>
                    <input class="form-control" data-f="bill_date" type="date" max="${CFG.today}"></div>
                <div class="col-12"><label class="l"><span class="pl">Purpose</span> <span class="req pr">*</span></label>
                    <textarea class="form-control" data-f="details" rows="2" maxlength="1000" placeholder="What was it for? e.g. Auto fare to Aliganj centre for the parents' meeting"></textarea></div>
                <div class="col-12">
                    <div class="drop sm" data-drop role="button" tabindex="0"><i class="bi bi-paperclip"></i>
                        <span><b>Attach the bill</b> – photo or PDF. You can add up to ${CFG.maxFiles} files (e.g. bill + payment proof).</span>
                        <input type="file" accept="image/*,application/pdf" multiple hidden></div>
                    <div class="files"></div>
                    <div class="ocr"></div>
                </div>
            </div>`;
        $('bills').appendChild(el);
        b.el = el;
        bills.push(b);
        bindBill(b);
        renumber();
        if (files && files.length) attach(b, files);
        if (focus) el.querySelector('[data-f="head"]').focus();
        refresh();
        return b;
    }
    const field = (b, f) => b.el.querySelector(`[data-f="${f}"]`);
    function bindBill(b) {
        const el = b.el;
        el.querySelector('.x').addEventListener('click', async () => {
            const filled = b.files.length || field(b, 'amount').value || field(b, 'bill_no').value;
            if (filled) { const r = await Swal.fire({ icon: 'question', title: 'Remove this bill?', showCancelButton: true, confirmButtonText: 'Remove', confirmButtonColor: '#dc2626' }); if (!r.isConfirmed) return; }
            bills.splice(bills.indexOf(b), 1); el.remove(); renumber(); refresh();
        });
        el.querySelectorAll('[data-f]').forEach((inp) => inp.addEventListener('input', () => {
            delete b.auto[inp.dataset.f]; inp.classList.remove('from-bill');
            if (inp.dataset.f === 'amount') amountCheck(b);
            refresh();
        }));
        el.querySelector('[data-f="head"]').addEventListener('change', refresh);
        const drop = el.querySelector('[data-drop]'), input = drop.querySelector('input');
        drop.addEventListener('click', () => input.click());
        drop.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } });
        input.addEventListener('change', () => { attach(b, [...input.files]); input.value = ''; });
        ['dragover', 'dragenter'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('drag'); }));
        ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, () => drop.classList.remove('drag')));
        drop.addEventListener('drop', (e) => { e.preventDefault(); attach(b, [...e.dataTransfer.files]); });
    }
    function renumber() { bills.forEach((b, i) => { b.el.querySelector('.no').textContent = i + 1; }); }

    async function attach(b, list) {
        const errs = [];
        for (const f of list) {
            if (b.files.length >= CFG.maxFiles) { errs.push(`At most ${CFG.maxFiles} files per bill.`); break; }
            const e = checkFile(f);
            if (e) { errs.push(e); continue; }
            const p = await prepare(f);
            b.files.push({ file: p, name: f.name, size: p.size, thumb: p.type.startsWith('image/') ? URL.createObjectURL(p) : '' });
        }
        if (errs.length) Swal.fire({ icon: 'warning', title: 'Some files were not added', html: [...new Set(errs)].map(esc).join('<br>') });
        renderFiles(b);
        if (!b.ocr && !b.reading && b.files.length) queueRead(b, b.files[0]);
        refresh();
    }
    function renderFiles(b) {
        b.el.querySelector('.files').innerHTML = b.files.map((f, i) => `
            <div class="file">${f.thumb ? `<img src="${f.thumb}" alt="">` : '<i class="bi bi-file-earmark-pdf ic"></i>'}
                <span class="nm" title="${esc(f.name)}">${esc(f.name)}</span><span class="text-muted">${kb(f.size)}</span>
                <button type="button" data-rm="${i}" title="Remove file">&times;</button></div>`).join('');
        b.el.querySelectorAll('[data-rm]').forEach((x) => x.addEventListener('click', () => { b.files.splice(+x.dataset.rm, 1); renderFiles(b); refresh(); }));
    }

    // ---------------------------------------------------------------- bill reading
    const queue = []; let running = 0;
    function queueRead(b, f) { b.reading = true; status(b, 'busy', '<span class="spinner-border spinner-border-sm me-1"></span> Reading the bill…'); queue.push([b, f]); pump(); }
    function pump() {
        while (running < 2 && queue.length) {
            const [b, f] = queue.shift();
            running++;
            readBill(b, f).finally(() => { running--; b.reading = false; pump(); });
        }
    }
    function status(b, kind, html) { const s = b.el.querySelector('.ocr'); s.className = 'ocr on ' + kind; s.innerHTML = html; }
    function fill(b, f, v) {
        const inp = field(b, f);
        if (!v || !inp) return false;
        if (inp.value && !b.auto[f]) return false;           // never overwrite what the person typed
        if (inp.tagName === 'SELECT' && ![...inp.options].some((o) => o.value === v)) return false;
        inp.value = v; b.auto[f] = true; inp.classList.add('from-bill');
        return true;
    }
    async function readBill(b, f) {
        if (!bills.includes(b)) return;
        const fd = new FormData(); fd.append('doc', f.file, f.name); fd.append('type', type());
        try {
            const r = await fetch('reimbursement_ocr.php', { method: 'POST', body: fd });
            const j = await r.json().catch(() => ({}));
            if (!bills.includes(b)) return;
            if (!j.success) { const m = j.message || 'Could not read the bill.'; status(b, 'warn', `<i class="bi bi-info-circle"></i> ${esc(m)}${/type the details/i.test(m) ? '' : ' Please type the details.'}`); return; }
            const x = j.fields;
            b.ocr = { amount: x.amount || null, bill_no: x.bill_no || '', bill_date: x.bill_date || '', vendor: x.vendor || '' };
            if (!x.is_bill) { status(b, 'warn', '<i class="bi bi-exclamation-triangle"></i> This file doesn\'t look like a bill or receipt. Please check that you attached the right file.'); return; }
            const got = [];
            if (fill(b, 'amount', x.amount ? String(x.amount) : '')) got.push(money(x.amount));
            if (fill(b, 'bill_no', x.bill_no)) got.push('bill no. ' + esc(x.bill_no));
            if (fill(b, 'bill_date', x.bill_date)) got.push(fmtDate(x.bill_date));
            if (fill(b, 'head', x.head)) got.push(esc(x.head));
            if (x.description && !field(b, 'details').value) { fill(b, 'details', x.description + (x.vendor ? ` (${x.vendor})` : '')); got.push('purpose'); }
            b.vendor = x.vendor || '';
            b.el.querySelector('.vendor').textContent = x.vendor ? '· ' + x.vendor : '';
            status(b, got.length ? 'ok' : 'warn', got.length
                ? `<i class="bi bi-magic"></i> Filled from the bill: ${got.join(', ')}. Please check the highlighted fields. <a href="#" data-reread>Read again</a>`
                : '<i class="bi bi-info-circle"></i> The bill was read, but nothing new could be filled in. Please type the details.');
            const rr = b.el.querySelector('[data-reread]');
            if (rr) rr.addEventListener('click', (e) => { e.preventDefault(); Object.keys(b.auto).forEach((k) => { field(b, k).value = ''; }); b.auto = {}; b.ocr = null; if (b.files[0]) queueRead(b, b.files[0]); });
            amountCheck(b);
            refresh();
        } catch (e) {
            if (bills.includes(b)) status(b, 'warn', '<i class="bi bi-wifi-off"></i> Could not reach the server to read the bill. Please type the details.');
        }
    }
    function amountCheck(b) {
        if (!b.ocr || !b.ocr.amount) return;
        const v = parseFloat(field(b, 'amount').value);
        if (v && Math.abs(v - b.ocr.amount) > 0.009) status(b, 'warn', `<i class="bi bi-exclamation-triangle"></i> The bill shows <b>${money(b.ocr.amount)}</b>, you entered <b>${money(v)}</b>. Please check – the reviewer will see both.`);
    }

    // ---------------------------------------------------------------- summary
    function refresh() {
        let total = 0;
        $('sumList').innerHTML = bills.length ? bills.map((b, i) => {
            const a = parseFloat(field(b, 'amount').value) || 0; total += a;
            b.el.querySelector('.amt').textContent = money(a);
            const hd = field(b, 'head').value || 'No head yet';
            return `<li><span>${i + 1}. ${esc(hd)}${field(b, 'bill_no').value ? ' · ' + esc(field(b, 'bill_no').value) : ''}</span><span>${money(a)}</span></li>`;
        }).join('') : '<li class="empty">Add a bill to start.</li>';
        $('sumTotal').textContent = money(total);
        const files = bills.reduce((t, b) => t + b.files.length, 0);
        $('sumCount').textContent = bills.length ? `${bills.length} bill${bills.length > 1 ? 's' : ''} · ${files} document${files === 1 ? '' : 's'}` : 'No bills yet';
    }

    // ---------------------------------------------------------------- claim type
    function setType() {
        const medi = type() === 'Mediclaim';
        $('mediCard').hidden = !medi;
        bills.forEach((b) => {
            const sel = field(b, 'head'), cur = sel.value;
            sel.innerHTML = headOptions(cur);
            b.el.querySelector('.hl').textContent = medi ? 'Bill type' : 'Claim head';
            b.el.querySelector('.pl').textContent = medi ? 'Notes' : 'Purpose';
            b.el.querySelector('.pr').hidden = medi;
        });
        refresh();
    }
    document.querySelectorAll('input[name="type"]').forEach((r) => r.addEventListener('change', setType));

    // ---------------------------------------------------------------- review & submit
    function problem(msg, el) {
        Swal.fire({ icon: 'warning', title: 'Please check your claim', text: msg }).then(() => {
            if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); setTimeout(() => el.focus && el.focus({ preventScroll: true }), 300); }
        });
        return false;
    }
    function validate() {
        if (!bills.length) return problem('Please add at least one bill.', $('addBill'));
        if (type() === 'Mediclaim') {
            const miss = [...document.querySelectorAll('[data-medi]')].find((x) => !x.value.trim());
            if (miss) return problem('Please fill in the patient and treatment details.', miss);
        }
        for (const [i, b] of bills.entries()) {
            const n = i + 1;
            if (!field(b, 'head').value) return problem(`Bill ${n}: please choose the ${type() === 'Mediclaim' ? 'bill type' : 'claim head'}.`, field(b, 'head'));
            const a = parseFloat(field(b, 'amount').value);
            if (!(a > 0)) return problem(`Bill ${n}: please enter the amount.`, field(b, 'amount'));
            if (!field(b, 'bill_no').value.trim()) return problem(`Bill ${n}: please enter the bill number.`, field(b, 'bill_no'));
            const d = field(b, 'bill_date').value;
            if (d && d > CFG.today) return problem(`Bill ${n}: the bill date can't be in the future.`, field(b, 'bill_date'));
            if (type() !== 'Mediclaim' && !field(b, 'details').value.trim()) return problem(`Bill ${n}: please write the purpose of the expense.`, field(b, 'details'));
            if (!b.files.length) return problem(`Bill ${n}: please attach the bill.`, b.el.querySelector('[data-drop]'));
            if (b.reading) return problem(`Bill ${n} is still being read. Please wait a moment.`, null);
        }
        return true;
    }
    const reviewModal = new bootstrap.Modal($('reviewModal'));
    $('reviewBtn').addEventListener('click', async () => {
        if (!validate()) return;
        let total = 0;
        $('rvBody').innerHTML = bills.map((b, i) => {
            const a = parseFloat(field(b, 'amount').value) || 0; total += a;
            const d = field(b, 'bill_date').value;
            const diff = b.ocr && b.ocr.amount && Math.abs(b.ocr.amount - a) > 0.009 ? `<div class="small text-warning-emphasis">Bill shows ${money(b.ocr.amount)}</div>` : '';
            return `<tr><td>${i + 1}</td><td>${esc(field(b, 'head').value)}</td>
                <td>${esc(field(b, 'bill_no').value)}${d ? `<div class="small text-muted">${fmtDate(d)}</div>` : ''}${b.vendor ? `<div class="small text-muted">${esc(b.vendor)}</div>` : ''}</td>
                <td>${esc(field(b, 'details').value)}</td><td class="text-center">${b.files.length}</td><td class="text-end">${money(a)}${diff}</td></tr>`;
        }).join('');
        $('rvTotal').textContent = money(total);
        $('rvSub').textContent = `${type()} · ${bills.length} bill${bills.length > 1 ? 's' : ''}`;
        const medi = type() === 'Mediclaim';
        $('rvMedi').innerHTML = medi ? `<div class="alert alert-light border small"><b>Patient:</b> ${esc($('m_name').value)} (${esc($('m_relation').value)})${$('m_age').value ? ', ' + esc($('m_age').value) + ' yrs' : ''} ·
            <b>Hospital:</b> ${esc($('m_hosp').value)} · <b>For:</b> ${esc($('m_ill').value)} · <b>Treatment:</b> ${fmtDate($('m_from').value)}${$('m_to').value ? ' – ' + fmtDate($('m_to').value) : ''}</div>` : '';
        // duplicates: twice in this claim, or claimed before
        const warn = [];
        const seen = {};
        bills.forEach((b, i) => {
            const k = field(b, 'bill_no').value.trim().toLowerCase();
            if (seen[k]) warn.push(`Bills ${seen[k]} and ${i + 1} have the same bill number (${esc(field(b, 'bill_no').value.trim())}).`); else seen[k] = i + 1;
        });
        $('rvDup').innerHTML = '';
        try {
            const fd = new FormData(); fd.append('action', 'check_bills');
            bills.forEach((b) => fd.append('bill_no[]', field(b, 'bill_no').value.trim()));
            const j = await (await fetch(location.pathname, { method: 'POST', body: fd })).json();
            (j.found || []).forEach((x) => warn.push(`Bill no. <b>${esc(x.bill_no)}</b> was already claimed in <a href="reimbursementstatus.php?reimbid=${encodeURIComponent(x.reimbid)}" target="_blank">${esc(x.reimbid)}</a> (${esc(x.status)}).`));
        } catch (e) { /* the reviewer checks anyway */ }
        if (warn.length) $('rvDup').innerHTML = `<div class="alert alert-warning dup"><b><i class="bi bi-exclamation-triangle"></i> Please check before submitting:</b><ul class="mb-0 mt-1">${[...new Set(warn)].map((w) => `<li>${w}</li>`).join('')}</ul></div>`;
        if (!CFG.hasBank) $('rvDup').insertAdjacentHTML('beforeend', '<div class="alert alert-warning dup"><i class="bi bi-bank"></i> No reimbursement bank account is on record. You can submit, but please <a href="bankdetails.php" target="_blank">add your bank details</a> so the amount can be paid.</div>');
        $('ack').checked = false; $('submitBtn').disabled = true;
        reviewModal.show();
    });
    $('ack').addEventListener('change', () => { $('submitBtn').disabled = !$('ack').checked; });

    $('submitBtn').addEventListener('click', () => {
        const btn = $('submitBtn');
        const fd = new FormData();
        fd.append('form-type', 'reimbursementapply');
        fd.append('type', type());
        fd.append('ack', '1');
        if (type() === 'Mediclaim') document.querySelectorAll('#mediCard [name]').forEach((x) => fd.append(x.name, x.value));
        bills.forEach((b, i) => {
            ['head', 'amount', 'bill_no', 'bill_date', 'details'].forEach((f) => fd.append(`items[${i}][${f}]`, field(b, f).value.trim()));
            fd.append(`items[${i}][vendor]`, b.vendor || '');
            if (b.ocr) fd.append(`items[${i}][ocr]`, JSON.stringify(b.ocr));
            b.files.forEach((f) => fd.append(`docs_${i}[]`, f.file, f.name));
        });
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Uploading 0%';
        const xhr = new XMLHttpRequest();
        xhr.open('POST', location.pathname);
        xhr.upload.onprogress = (e) => { if (e.lengthComputable) btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span> ${e.loaded < e.total ? 'Uploading ' + Math.round(e.loaded / e.total * 100) + '%' : 'Saving…'}`; };
        const done = () => { btn.disabled = !$('ack').checked; btn.innerHTML = '<i class="bi bi-send"></i> Submit claim'; };
        xhr.onload = async () => {
            let j = {};
            try { j = JSON.parse(xhr.responseText); } catch (e) { /* not JSON */ }
            if (j.success) {
                submitted = true;
                reviewModal.hide();
                const r = await Swal.fire({
                    icon: 'success', title: 'Claim submitted',
                    html: `Your claim number is <b style="font-size:1.1em">${esc(j.claim_no)}</b><br>${j.bills} bill${j.bills > 1 ? 's' : ''} · ${money(j.total)}<br><span class="small text-muted">We have emailed you the acknowledgement.</span>`,
                    showCancelButton: true, confirmButtonText: 'Track this claim', cancelButtonText: 'Submit another claim', allowOutsideClick: false,
                });
                location.href = r.isConfirmed ? 'reimbursementstatus.php?reimbid=' + encodeURIComponent(j.claim_no) : location.pathname;
            } else {
                done();
                Swal.fire({ icon: 'error', title: 'Claim not submitted', text: j.message || 'Something went wrong. Please try again.' });
            }
        };
        xhr.onerror = () => { done(); Swal.fire({ icon: 'error', title: 'Claim not submitted', text: 'Please check your internet connection and try again.' }); };
        xhr.send(fd);
    });

    // ---------------------------------------------------------------- start
    const bulk = $('bulkDrop'), bulkInput = $('bulkInput');
    async function bulkAdd(list) {
        list = [...list];
        if (!list.length) return;
        // an empty first bill takes the first file
        const empty = bills.find((b) => !b.files.length && !field(b, 'amount').value && !field(b, 'bill_no').value);
        if (empty) attach(empty, [list.shift()]);
        for (const f of list) { if (!addBill([f])) break; }
    }
    bulk.addEventListener('click', () => bulkInput.click());
    bulk.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); bulkInput.click(); } });
    bulkInput.addEventListener('change', () => { bulkAdd(bulkInput.files); bulkInput.value = ''; });
    ['dragover', 'dragenter'].forEach((ev) => bulk.addEventListener(ev, (e) => { e.preventDefault(); bulk.classList.add('drag'); }));
    ['dragleave', 'drop'].forEach((ev) => bulk.addEventListener(ev, () => bulk.classList.remove('drag')));
    bulk.addEventListener('drop', (e) => { e.preventDefault(); bulkAdd(e.dataTransfer.files); });
    $('addBill').addEventListener('click', () => addBill([], true));
    // bills photographed on the phone (QR code, see phone-link.js) arrive here one by one: each becomes a bill
    window.RBAddFiles = (files) => { if (!$('claimForm').querySelector('fieldset').disabled) bulkAdd(files); };
    window.addEventListener('beforeunload', (e) => { if (!submitted && bills.some((b) => b.files.length || field(b, 'amount').value)) { e.preventDefault(); e.returnValue = ''; } });

    if (!$('claimForm').querySelector('fieldset').disabled) addBill([]);
    setType();
})();
