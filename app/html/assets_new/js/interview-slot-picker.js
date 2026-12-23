/*
 * Interview slot picker: the applicant picks 3 open interview slots (set by the admin on rssi-member/interview_slots.php).
 * Used on rssi.in/signup and on tap/application_form.php. Loads the slots from api/interview_slots.php.
 * Step 1: pick a date on a month calendar. Step 2: pick a time on that date. Repeat until 3 are chosen.
 *
 *   const picker = InterviewSlotPicker.mount(element, {
 *       api: 'https://login.rssi.in/api/interview_slots.php',
 *       branch: '3',                 // preferred branch id; null shows "choose the branch first"
 *       name: 'interview_slots[]',   // hidden inputs, in order of preference
 *       selected: [{ id, start, end }],
 *   });
 *   picker.setBranch('4');
 */
(function () {
    'use strict';
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const DAYS_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const RANK = ['1st', '2nd', '3rd', '4th', '5th'];
    const pad = (n) => String(n).padStart(2, '0');

    // "2027-01-05 10:30" -> parts (India time as given, no time-zone conversion)
    function parse(s) {
        const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
        if (!m) return null;
        const d = new Date(+m[1], +m[2] - 1, +m[3]);
        return { date: `${m[1]}-${m[2]}-${m[3]}`, dow: d.getDay(), wd: DAYS[d.getDay()], day: +m[3], m: +m[2] - 1, mon: MONTHS[+m[2] - 1], year: +m[1], h: +m[4], mi: +m[5] };
    }
    const time = (p) => `${(p.h % 12) || 12}:${pad(p.mi)} ${p.h < 12 ? 'AM' : 'PM'}`;
    const dayLabel = (p) => `${p.wd}, ${pad(p.day)} ${p.mon} ${p.year}`;
    const slotLabel = (s) => { const a = parse(s.start), b = parse(s.end); return a && b ? `${dayLabel(a)} · ${time(a)} – ${time(b)}` : ''; };

    function addStyles() {
        if (document.getElementById('isp-style')) return;
        const st = document.createElement('style');
        st.id = 'isp-style';
        st.textContent = `
        .isp{position:relative;max-width:760px;min-width:0}
        .isp-steps{display:flex;gap:6px;flex-wrap:wrap;font-size:.84rem;color:#555;margin-bottom:10px}
        .isp-steps span{background:#f1f4f8;border-radius:14px;padding:3px 10px}
        .isp-steps b{color:#3567d6}
        .isp-grid{display:grid;grid-template-columns:minmax(0,290px) minmax(0,1fr);gap:16px;align-items:start}
        @media (max-width:640px){.isp-grid{grid-template-columns:minmax(0,1fr)}}
        .isp-box{border:1px solid #e3e7ed;border-radius:10px;padding:10px;background:#fff;min-width:0}
        .isp-h{font-size:.8rem;font-weight:700;color:#2a4f9e;text-transform:uppercase;letter-spacing:.03em;margin-bottom:6px}
        .isp-cal-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px}
        .isp-cal-top b{font-size:.95rem}
        .isp-nav{border:1px solid #d6dbe1;background:#fff;border-radius:6px;width:30px;height:28px;line-height:1;font-size:1rem}
        .isp-nav[disabled]{opacity:.35}
        .isp-cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:3px;text-align:center}
        .isp-cal .dh{font-size:.68rem;color:#8a94a3;padding:2px 0}
        .isp-day{border:0;background:none;border-radius:8px;padding:5px 0 7px;font-size:.88rem;color:#b5bcc6;position:relative;line-height:1.1;cursor:default}
        .isp-day.av{background:#eef4ff;color:#2a4f9e;font-weight:600;cursor:pointer}
        .isp-day.av:hover{background:#dbe7ff}
        .isp-day.sel{background:#3567d6;color:#fff}
        .isp-day .dot{position:absolute;left:50%;bottom:2px;transform:translateX(-50%);font-size:.58rem;font-weight:700;color:#198754;line-height:1}
        .isp-day.sel .dot{color:#fff}
        .isp-legend{font-size:.72rem;color:#6c757d;margin-top:6px}
        .isp-legend i{display:inline-block;width:10px;height:10px;border-radius:3px;background:#eef4ff;border:1px solid #9ec5fe;vertical-align:-1px;margin-right:3px}
        .isp-times{display:flex;flex-wrap:wrap;gap:8px}
        .isp-time{border:1px solid #9ec5fe;background:#fff;color:#2a4f9e;border-radius:20px;padding:6px 12px;font-size:.86rem;cursor:pointer}
        .isp-time:hover{background:#eef4ff}
        .isp-time.on{background:#3567d6;border-color:#3567d6;color:#fff}
        .isp-time .r{display:inline-block;background:#fff;color:#3567d6;border-radius:10px;font-size:.7rem;font-weight:700;padding:0 6px;margin-left:6px}
        .isp-hint{font-size:.8rem;color:#6c757d;margin-top:8px}
        .isp-hint.warn{color:#b35c00}
        .isp-progress{display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:.84rem;margin:14px 0 6px}
        @media (max-width:576px){.isp-picks li{padding:6px 8px;gap:6px}}
        .isp-progress .bar{flex:0 0 120px;height:6px;border-radius:3px;background:#e9ecef;overflow:hidden}
        .isp-progress .bar i{display:block;height:100%;background:#198754}
        .isp-picks{list-style:none;padding:0;margin:0}
        .isp-picks li{display:flex;align-items:center;gap:10px;border:1px solid #e3e7ed;border-radius:8px;padding:6px 10px;margin-bottom:6px;background:#fafbfc;font-size:.9rem;min-width:0}
        .isp-picks li > span:nth-child(2){flex:1;min-width:0}
        .isp-picks li.empty{border-style:dashed;color:#9aa3ad;background:#fff}
        .isp-picks li.gone{border-color:#f1aeb5;background:#fff5f5}
        .isp-picks .rk{font-weight:700;color:#3567d6;min-width:34px}
        .isp-picks .act{display:flex;gap:2px}
        .isp-picks .act button{border:0;background:none;padding:0 5px;font-size:1rem;line-height:1;color:#6c757d}
        .isp-picks .act button.x{color:#dc3545;font-size:1.15rem}
        .isp-picks .act button[disabled]{opacity:.25}
        .isp-note{font-size:.8rem;color:#6c757d;margin-top:6px}
        .isp-msg{font-size:.88rem;border-radius:8px;padding:8px 10px;background:#f6f8fa;color:#555}
        .isp-carrier{position:absolute;left:0;bottom:0;opacity:0;width:100%;height:1px;border:0;padding:0;pointer-events:none}
        .isp.readonly .isp-picks .act{display:none}`;
        document.head.appendChild(st);
    }

    function mount(el, opts) {
        addStyles();
        const o = Object.assign({ name: 'interview_slots[]', selected: [], branch: null, readOnly: false }, opts || {});
        const state = { slots: [], picks: [], need: 3, max: 3, date: null, month: null, loaded: false, error: '', hint: '' };
        state.picks = (o.selected || []).map((s) => ({ id: +s.id, start: s.start, end: s.end, gone: true }));
        el.classList.add('isp');
        if (o.readOnly) el.classList.add('readonly');

        const live = () => state.picks.filter((p) => !p.gone);

        function calendarHtml(byDate, dates) {
            const [y, m] = state.month.split('-').map(Number);           // month shown: "YYYY-MM"
            const first = new Date(y, m - 1, 1);
            const daysIn = new Date(y, m, 0).getDate();
            const firstMonth = dates[0].slice(0, 7), lastMonth = dates[dates.length - 1].slice(0, 7);
            const pickedByDate = {};
            live().forEach((p, i) => { const d = parse(p.start).date; (pickedByDate[d] = pickedByDate[d] || []).push(i + 1); });
            let cells = DAYS.map((d) => `<div class="dh">${d.slice(0, 2)}</div>`).join('');
            for (let i = 0; i < first.getDay(); i++) cells += '<div></div>';
            for (let d = 1; d <= daysIn; d++) {
                const key = `${y}-${pad(m)}-${pad(d)}`;
                const av = !!byDate[key];
                const ranks = pickedByDate[key];
                cells += `<button type="button" class="isp-day ${av ? 'av' : ''} ${key === state.date ? 'sel' : ''}" ${av ? `data-date="${key}" title="${byDate[key].length} time${byDate[key].length > 1 ? 's' : ''} available"` : 'disabled'}>
                    ${d}${ranks ? `<span class="dot">${ranks.map((r) => RANK[r - 1]).join(' ')}</span>` : ''}</button>`;
            }
            return `<div class="isp-box">
                <div class="isp-h">Step 1 · Choose a date</div>
                <div class="isp-cal-top">
                    <button type="button" class="isp-nav" data-month="-1" ${state.month <= firstMonth ? 'disabled' : ''} aria-label="Previous month">&lsaquo;</button>
                    <b>${MONTHS_LONG[m - 1]} ${y}</b>
                    <button type="button" class="isp-nav" data-month="1" ${state.month >= lastMonth ? 'disabled' : ''} aria-label="Next month">&rsaquo;</button>
                </div>
                <div class="isp-cal">${cells}</div>
                <div class="isp-legend"><i></i> Dates with interview times</div>
            </div>`;
        }

        function timesHtml(byDate) {
            const slots = byDate[state.date] || [];
            const p = parse(slots[0].start);
            const ids = live().map((x) => x.id);
            return `<div class="isp-box">
                <div class="isp-h">Step 2 · Choose a time</div>
                <div class="mb-2 small">Times on <b>${DAYS_LONG[p.dow]}, ${p.day} ${MONTHS_LONG[p.m]} ${p.year}</b>:</div>
                <div class="isp-times">${slots.map((s) => {
                    const i = ids.indexOf(s.id);
                    const a = parse(s.start), b = parse(s.end);
                    return `<button type="button" class="isp-time ${i >= 0 ? 'on' : ''}" data-id="${s.id}">${time(a)} – ${time(b)}${i >= 0 ? `<span class="r">${RANK[i]}</span>` : ''}</button>`;
                }).join('')}</div>
                <div class="isp-hint ${state.hint ? 'warn' : ''}">${state.hint ? esc(state.hint) : 'Tap a time to add it to your choices. Tap it again to remove it.'}</div>
            </div>`;
        }

        function picksHtml() {
            const rows = [];
            const n = Math.max(state.need, state.picks.length);
            for (let i = 0; i < n; i++) {
                const p = state.picks[i];
                if (!p) { rows.push(`<li class="empty"><span class="rk">${RANK[i]}</span><span>Not chosen yet</span></li>`); continue; }
                rows.push(`<li class="${p.gone && !o.readOnly ? 'gone' : ''}"><span class="rk">${RANK[i]}</span><span>${esc(slotLabel(p))}` +
                    (p.gone && !o.readOnly ? '<br><small class="text-danger">No longer available – please remove it and choose another time.</small>' : '') +
                    `</span><span class="act">
                        <button type="button" data-up="${i}" title="Move up" ${i === 0 ? 'disabled' : ''}>&uarr;</button>
                        <button type="button" data-down="${i}" title="Move down" ${i === state.picks.length - 1 ? 'disabled' : ''}>&darr;</button>
                        <button type="button" class="x" data-remove="${i}" title="Remove">&times;</button></span></li>`);
            }
            return rows.length ? `<ul class="isp-picks">${rows.join('')}</ul>` : '';
        }

        function draw() {
            const byDate = {};
            state.slots.forEach((s) => { const p = parse(s.start); (byDate[p.date] = byDate[p.date] || []).push(s); });
            const dates = Object.keys(byDate).sort();
            if (!state.date || !byDate[state.date]) state.date = dates[0] || null;
            if (state.date && (!state.month || !dates.some((d) => d.startsWith(state.month)))) state.month = state.date.slice(0, 7);
            const picked = live().length;
            let html = '';

            if (o.readOnly) {
                html += picksHtml();
            } else if (o.branch === null || o.branch === '') {
                html += '<div class="isp-msg"><i class="bi bi-geo-alt"></i> Choose your preferred branch first to see the interview times.</div>';
            } else if (!state.loaded) {
                html += '<div class="isp-msg"><span class="spinner-border spinner-border-sm me-2"></span>Loading interview times…</div>';
            } else if (state.error) {
                html += `<div class="isp-msg text-danger">${esc(state.error)}</div>`;
            } else if (!dates.length) {
                html += '<div class="isp-msg"><i class="bi bi-calendar-x"></i> No interview times are open right now. You can still apply – we will contact you to fix a time.</div>';
                if (state.picks.length) html += picksHtml();
            } else {
                html += `<div class="isp-steps"><span><b>1</b> Choose a date</span><span><b>2</b> Choose a time</span><span><b>3</b> Repeat until you have ${state.need} choices</span></div>`;
                html += `<div class="isp-grid">${calendarHtml(byDate, dates)}${timesHtml(byDate)}</div>`;
                html += `<div class="isp-progress"><b>Your choices</b><span class="bar"><i style="width:${Math.round(picked / state.need * 100)}%"></i></span>
                    <span class="${picked >= state.need ? 'text-success' : 'text-muted'}">${picked >= state.need ? '<i class="bi bi-check-circle-fill"></i> All ' + state.need + ' chosen' : picked + ' of ' + state.need + ' chosen'}</span></div>`;
                html += picksHtml();
                html += '<div class="isp-note"><i class="bi bi-info-circle"></i> Your 1st choice is the time that suits you best – use the arrows to change the order. We will try to schedule your interview in one of these times, but the final time depends on our requirements and will be confirmed by email.</div>';
            }
            // hidden values + validity
            html += live().map((p) => `<input type="hidden" name="${esc(o.name)}" value="${p.id}">`).join('');
            html += `<input class="isp-carrier" tabindex="-1" aria-hidden="true">`;
            el.innerHTML = html;
            const carrier = el.querySelector('.isp-carrier');
            const waitingBranch = !o.readOnly && (o.branch === null || o.branch === '');
            const ok = o.readOnly || (state.loaded && (state.need === 0 || picked >= state.need));
            carrier.value = ok && !waitingBranch ? 'ok' : '';
            carrier.required = true;
            carrier.setCustomValidity(carrier.value ? '' : (waitingBranch ? 'Please choose your preferred branch first.'
                : !state.loaded ? 'Interview times are still loading.' : `Please choose ${state.need} interview times (${picked} chosen so far).`));
        }

        el.addEventListener('click', (e) => {
            if (o.readOnly) return;
            const t = e.target;
            const d = t.closest('.isp-day.av');
            if (d) { state.date = d.dataset.date; state.hint = ''; draw(); return; }
            const nav = t.closest('.isp-nav');
            if (nav && !nav.disabled) {
                const [y, m] = state.month.split('-').map(Number);
                const nd = new Date(y, m - 1 + (+nav.dataset.month), 1);
                state.month = `${nd.getFullYear()}-${pad(nd.getMonth() + 1)}`;
                const firstAv = state.slots.map((s) => parse(s.start).date).sort().find((x) => x.startsWith(state.month));
                if (firstAv) state.date = firstAv;
                state.hint = '';
                draw();
                return;
            }
            const tm = t.closest('.isp-time');
            if (tm) {
                const id = +tm.dataset.id;
                const i = state.picks.findIndex((p) => p.id === id && !p.gone);
                state.hint = '';
                if (i >= 0) state.picks.splice(i, 1);
                else if (live().length >= state.max) state.hint = `You already have ${state.max} choices. Remove one below (×) to choose this time instead.`;
                else {
                    const s = state.slots.find((x) => x.id === id);
                    const g = state.picks.findIndex((p) => p.gone);      // replaces a "no longer available" one
                    if (g >= 0) state.picks.splice(g, 1, { ...s, gone: false }); else state.picks.push({ ...s, gone: false });
                }
                draw();
                return;
            }
            const up = t.closest('[data-up]'), down = t.closest('[data-down]'), rm = t.closest('[data-remove]');
            if (up && !up.disabled) { const i = +up.dataset.up; [state.picks[i - 1], state.picks[i]] = [state.picks[i], state.picks[i - 1]]; draw(); }
            else if (down && !down.disabled) { const i = +down.dataset.down; [state.picks[i + 1], state.picks[i]] = [state.picks[i], state.picks[i + 1]]; draw(); }
            else if (rm) { state.picks.splice(+rm.dataset.remove, 1); state.hint = ''; draw(); }
        });

        async function load() {
            if (o.readOnly) { state.picks.forEach((p) => p.gone = false); state.loaded = true; draw(); return; }
            state.loaded = false; state.error = ''; draw();
            if (o.branch === null || o.branch === '') return;
            try {
                const r = await fetch(`${o.api}?branch=${encodeURIComponent(o.branch)}`, { cache: 'no-store' });
                const j = await r.json();
                state.slots = (j.slots || []).map((s) => ({ id: +s.id, start: s.start, end: s.end }));
                state.max = j.picks || 3;
                state.need = Math.min(state.max, state.slots.length);
                const open = new Set(state.slots.map((s) => s.id));
                state.picks.forEach((p) => { p.gone = !open.has(p.id); });
                const first = state.picks.find((p) => !p.gone);
                if (first) { state.date = parse(first.start).date; state.month = state.date.slice(0, 7); }
            } catch (e) {
                state.error = 'Could not load the interview times. Please check your connection and reload the page.';
            }
            state.loaded = true;
            draw();
        }

        load();
        return {
            setBranch(b) { if (String(b ?? '') === String(o.branch ?? '')) return; o.branch = b; state.date = null; state.month = null; load(); },
            reload: load,
            picks: () => live(),
        };
    }

    window.InterviewSlotPicker = { mount, label: slotLabel };
})();
