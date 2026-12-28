<?php
/*
 * Shared calendar in the interview_slots.php layout (left: round "+" button, mini month, filters, summary, legend;
 * top: Today ‹ › title, Day / Week / Month / Date range). Used by appointments, closing duty, holidays,
 * workday exceptions and class day exceptions.
 *
 *   echo ui_cal_css();
 *   echo ui_cal_html(['add' => 'New appointment', 'side' => '<div class="side-box">…</div>', 'legend' => [['ok', 'Done'], …], 'hint' => '…']);
 *   echo ui_cal_js();   // defines window.UICal
 *   UICal.init({
 *     load: (from, to) => Promise<[{date:'Y-m-d', time:'HH:MM'|'', title, sub, kind:'ok|wait|info|bad|muted', id, mark}]>,
 *     onEvent: ev => …, onDay: 'Y-m-d' => …, onAdd: () => …, view: 'month', summary: (events, from, to) => html
 *   });
 *   UICal.reload();
 */
if (!function_exists('ui_cal_css')) {
    function ui_cal_css(): string
    {
        return <<<CSS
        <style>
            :root { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; }
            .cal { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; padding: 18px; align-items: start; }
            @media (max-width: 991px) { .cal { grid-template-columns: minmax(0, 1fr); } }
            .cal-side { display: flex; flex-direction: column; gap: 14px; }
            .cal-add { border-radius: 24px; padding: 10px 18px; font-weight: 600; box-shadow: 0 1px 3px rgba(60,64,67,.3); background: #fff; border: 0; display: inline-flex; align-items: center; gap: 8px; color: #3c4043; width: fit-content; }
            .cal-add:hover { box-shadow: 0 2px 6px rgba(60,64,67,.35); background: #f8fafd; }
            .cal-add i { color: var(--c-blue); font-size: 22px; line-height: 1; }
            .mini-top { display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 14px; padding: 0 4px 6px; }
            .mini-top button, .cal-nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
            .mini-top button:hover, .cal-nav button:hover { background: #f1f3f4; }
            .mini { display: grid; grid-template-columns: repeat(7, 1fr); text-align: center; row-gap: 2px; }
            .mini .dh { font-size: 11px; color: var(--c-sub); padding: 2px 0; }
            .mini button { border: 0; background: none; height: 30px; width: 30px; margin: 0 auto; border-radius: 50%; font-size: 12px; color: #3c4043; position: relative; padding: 0; }
            .mini button.out { color: #b0b5bd; }
            .mini button:hover { background: #f1f3f4; }
            .mini button.inrange { background: #e8f0fe; border-radius: 0; width: 100%; }
            .mini button.today { color: #fff; background: var(--c-blue); border-radius: 50%; width: 30px; }
            .mini button .d { position: absolute; bottom: 2px; left: 50%; transform: translateX(-50%); width: 4px; height: 4px; border-radius: 50%; background: #1e8e3e; }
            .side-box { border-top: 1px solid var(--c-line); padding-top: 12px; font-size: 13px; }
            .side-box h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 8px; }
            .stat { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; }
            .stat b { font-weight: 600; white-space: nowrap; }
            .lg { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; }
            .lg i { width: 12px; height: 12px; border-radius: 3px; display: inline-block; background: var(--bg); border-left: 3px solid var(--bd); }
            .cal-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 10px; }
            .cal-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 5px 14px; font-weight: 500; color: #3c4043; }
            .cal-bar .today:hover { background: #f8f9fa; }
            .cal-nav { display: flex; }
            .cal-title { font-size: 20px; font-weight: 500; color: #3c4043; margin: 0 6px 0 2px; white-space: nowrap; }
            .seg { margin-left: auto; display: inline-flex; border: 1px solid #dadce0; border-radius: 6px; overflow: hidden; }
            .seg button { border: 0; background: #fff; padding: 5px 14px; font-size: 14px; color: #3c4043; }
            .seg button + button { border-left: 1px solid #dadce0; }
            .seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
            .range { display: none; align-items: center; gap: 6px; font-size: 13px; }
            .range.on { display: inline-flex; }
            .range input { border: 1px solid #dadce0; border-radius: 6px; padding: 4px 8px; font-size: 13px; }
            .cal-main { background: #fff; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; position: relative; min-height: 420px; }
            .cal-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: uicld 1s linear infinite; display: none; }
            .cal-main.busy .cal-loading { display: block; }
            @keyframes uicld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
            .k-ok { --bg: #e6f4ea; --bd: #1e8e3e; --fg: #0d652d; } .k-wait { --bg: #fef7e0; --bd: #f9ab00; --fg: #7a5600; }
            .k-info { --bg: #e8f0fe; --bd: #1a73e8; --fg: #174ea6; } .k-bad { --bg: #fce8e6; --bd: #d93025; --fg: #a50e0e; }
            .k-muted { --bg: #f1f3f4; --bd: #9aa0a6; --fg: #3c4043; }
            .tg-head { display: grid; border-bottom: 1px solid var(--c-line); }
            .tg-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; }
            .tg-dh:first-child { border-left: 0; }
            .tg-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
            .tg-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
            .tg-dh:hover .n { background: #f1f3f4; }
            .tg-dh.today .w { color: var(--c-blue); }
            .tg-dh.today .n { background: var(--c-blue); color: #fff; }
            .wk { display: grid; min-height: 380px; }
            .wk-col { border-left: 1px solid var(--c-line); padding: 6px 4px; display: flex; flex-direction: column; gap: 4px; cursor: cell; min-width: 0; }
            .wk-col:first-child { border-left: 0; }
            .ev { border-radius: 6px; padding: 4px 6px; font-size: 11.5px; line-height: 1.3; cursor: pointer; background: var(--bg); border-left: 3px solid var(--bd); color: var(--fg); position: relative; transition: transform .08s, box-shadow .08s; }
            .ev:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); }
            .ev .t { font-weight: 600; }
            .ev .b { opacity: .85; overflow: hidden; text-overflow: ellipsis; }
            .ev .mk { position: absolute; top: 3px; right: 6px; font-weight: 800; }
            .day-list { padding: 14px 16px; display: flex; flex-direction: column; gap: 6px; }
            .day-list .ev { font-size: 13px; padding: 8px 10px; }
            .mg-head, .mg { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
            .mg-head div { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
            .mg-cell { min-height: 110px; border-right: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); padding: 4px; cursor: pointer; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
            .mg-cell:nth-child(7n) { border-right: 0; }
            .mg-cell:hover { background: #f8fafd; }
            .mg-cell.out { background: #fafbfc; }
            .mg-cell.out .dn { color: #b0b5bd; }
            .mg-cell .dn { font-size: 12px; font-weight: 500; text-align: center; width: 24px; height: 24px; line-height: 24px; border-radius: 50%; margin: 0 auto 2px; }
            .mg-cell.today .dn { background: var(--c-blue); color: #fff; }
            .mg-ev { font-size: 11px; border-radius: 4px; padding: 1px 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #3c4043; }
            .mg-ev::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: var(--bd); margin-right: 4px; vertical-align: 0; }
            .mg-ev:hover { background: #f1f3f4; }
            .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
            .mg-more:hover { background: #f1f3f4; }
            .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
            .sc-day:last-child { border-bottom: 0; }
            .sc-date { cursor: pointer; }
            .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
            .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
            .sc-date.today .n { color: var(--c-blue); }
            .sc-list { display: flex; flex-direction: column; gap: 2px; }
            .sc-ev { display: flex; align-items: center; gap: 10px; padding: 5px 8px; border-radius: 6px; cursor: pointer; font-size: 13.5px; }
            .sc-ev:hover { background: #f1f3f4; }
            .sc-ev .dot { width: 9px; height: 9px; border-radius: 50%; background: var(--bd); flex: 0 0 auto; }
            .sc-ev .tm { width: 70px; flex: 0 0 auto; color: #3c4043; font-weight: 600; }
            .sc-ev .tt { font-weight: 600; color: #3c4043; }
            .sc-ev .br { color: var(--c-sub); flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .cal-empty { text-align: center; color: var(--c-sub); padding: 60px 20px; }
            .cal-empty i { font-size: 36px; display: block; margin-bottom: 6px; color: #c4c8ce; }
        </style>
        CSS;
    }

    function ui_cal_html(array $o = []): string
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $add = !empty($o['add']) ? '<button type="button" class="cal-add" id="calAdd"><i class="bi bi-plus-lg"></i> ' . $e($o['add']) . '</button>' : '';
        $legend = '';
        foreach ($o['legend'] ?? [] as [$k, $t]) $legend .= '<div class="lg k-' . $e($k) . '"><i></i> ' . $e($t) . '</div>';
        $legend = $legend ? '<div class="side-box"><h6>Legend</h6>' . $legend . (!empty($o['hint']) ? '<div class="small text-muted mt-1">' . $e($o['hint']) . '</div>' : '') . '</div>' : '';
        $views = '';
        foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'range' => 'Date range'] as $k => $t) $views .= '<button type="button" data-view="' . $k . '">' . $t . '</button>';
        return '<div class="cal"><aside class="cal-side">' . $add
            . '<div><div class="mini-top"><button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button><span id="miniTitle"></span><button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button></div><div class="mini" id="mini"></div></div>'
            . ($o['side'] ?? '') . '<div class="side-box"><h6 id="sumTitle">This month</h6><div id="calSum"></div></div>' . $legend . '</aside>'
            . '<div><div class="cal-bar"><button type="button" class="today" id="todayBtn">Today</button>'
            . '<div class="cal-nav"><button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button><button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button></div>'
            . '<div class="cal-title" id="calTitle"></div><div class="range" id="rangeBox"><input type="date" id="rFrom" aria-label="From"> <span>to</span> <input type="date" id="rTo" aria-label="To"></div>'
            . '<div class="seg" role="group">' . $views . '</div></div>'
            . '<div class="cal-main" id="calMain"><div class="cal-loading"></div><div id="calView"></div></div></div></div>';
    }

    function ui_cal_js(): string
    {
        return <<<'JS'
        <script>
        window.UICal = (function () {
            const $ = id => document.getElementById(id);
            const pad = n => String(n).padStart(2, '0');
            const ymd = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
            const parse = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
            const add = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const MON = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const today = ymd(new Date());
            let o = {}, view = 'month', cur = new Date(), mini = new Date(), rFrom = null, rTo = null, events = [], byId = {}, seq = 0;

            const range = () => {
                if (view === 'day') return [ymd(cur), ymd(cur)];
                if (view === 'week') { const s = add(cur, -cur.getDay()); return [ymd(s), ymd(add(s, 6))]; }
                if (view === 'range') return [rFrom, rTo];
                const f = new Date(cur.getFullYear(), cur.getMonth(), 1), s = add(f, -f.getDay());
                const l = new Date(cur.getFullYear(), cur.getMonth() + 1, 0), e = add(l, 6 - l.getDay());
                return [ymd(s), ymd(e)];
            };
            const title = () => {
                if (view === 'day') return cur.getDate() + ' ' + MON[cur.getMonth()] + ' ' + cur.getFullYear();
                if (view === 'week') { const [a, b] = range().map(parse); return a.getMonth() === b.getMonth() ? MON[a.getMonth()] + ' ' + a.getFullYear() : MON[a.getMonth()].slice(0, 3) + ' – ' + MON[b.getMonth()].slice(0, 3) + ' ' + b.getFullYear(); }
                if (view === 'range') return '';
                return MON[cur.getMonth()] + ' ' + cur.getFullYear();
            };
            const evHtml = (e, cls) => { byId[e._k] = e; return `<div class="${cls} k-${esc(e.kind || 'info')}" data-k="${e._k}" title="${esc((e.time ? e.time + ' · ' : '') + e.title + (e.sub ? ' · ' + e.sub : ''))}">`
                + (cls === 'ev' ? `<div class="t">${e.time ? esc(e.time) + ' ' : ''}${esc(e.title)}</div>${e.sub ? `<div class="b">${esc(e.sub)}</div>` : ''}${e.mark ? `<span class="mk">${esc(e.mark)}</span>` : ''}` : `${e.time ? esc(e.time) + ' ' : ''}${esc(e.title)}`) + '</div>'; };
            const dayEvents = d => events.filter(e => e.date === d).sort((a, b) => (a.time || '').localeCompare(b.time || ''));

            function draw() {
                byId = {};
                const v = $('calView'), [from, to] = range();
                document.querySelectorAll('.seg button').forEach(b => b.classList.toggle('on', b.dataset.view === view));
                $('rangeBox').classList.toggle('on', view === 'range');
                $('calTitle').textContent = title();
                if (view === 'month') {
                    let h = '<div class="mg-head">' + WD.map(w => `<div>${w}</div>`).join('') + '</div><div class="mg">';
                    for (let d = parse(from); ymd(d) <= to; d = add(d, 1)) {
                        const k = ymd(d), es = dayEvents(k);
                        h += `<div class="mg-cell${d.getMonth() !== cur.getMonth() ? ' out' : ''}${k === today ? ' today' : ''}" data-day="${k}"><div class="dn">${d.getDate()}</div>`
                            + es.slice(0, 3).map(e => evHtml(e, 'mg-ev')).join('') + (es.length > 3 ? `<div class="mg-more" data-goto="${k}">+${es.length - 3} more</div>` : '') + '</div>';
                    }
                    v.innerHTML = h + '</div>';
                } else if (view === 'week' || view === 'day') {
                    const days = []; for (let d = parse(from); ymd(d) <= to; d = add(d, 1)) days.push(ymd(d));
                    const cols = `grid-template-columns: repeat(${days.length}, minmax(0, 1fr))`;
                    if (view === 'day') {
                        const es = dayEvents(days[0]);
                        v.innerHTML = `<div class="tg-head" style="${cols}"><div class="tg-dh${days[0] === today ? ' today' : ''}"><div class="w">${WD[parse(days[0]).getDay()]}</div><div class="n">${parse(days[0]).getDate()}</div></div></div>`
                            + `<div class="day-list" data-day="${days[0]}">${es.length ? es.map(e => evHtml(e, 'ev')).join('') : '<div class="cal-empty"><i class="bi bi-calendar"></i>Nothing on this day.</div>'}</div>`;
                    } else {
                        v.innerHTML = `<div class="tg-head" style="${cols}">` + days.map(k => `<div class="tg-dh${k === today ? ' today' : ''}" data-goto="${k}"><div class="w">${WD[parse(k).getDay()]}</div><div class="n">${parse(k).getDate()}</div></div>`).join('') + '</div>'
                            + `<div class="wk" style="${cols}">` + days.map(k => `<div class="wk-col" data-day="${k}">${dayEvents(k).map(e => evHtml(e, 'ev')).join('')}</div>`).join('') + '</div>';
                    }
                } else {
                    let h = '';
                    for (let d = parse(from); ymd(d) <= to; d = add(d, 1)) {
                        const k = ymd(d), es = dayEvents(k); if (!es.length) continue;
                        h += `<div class="sc-day"><div class="sc-date${k === today ? ' today' : ''}" data-goto="${k}"><div class="n">${d.getDate()}</div><div class="w">${WD[d.getDay()]}, ${MON[d.getMonth()].slice(0, 3)}</div></div><div class="sc-list">`
                            + es.map(e => { byId[e._k] = e; return `<div class="sc-ev k-${esc(e.kind || 'info')}" data-k="${e._k}"><span class="dot"></span><span class="tm">${esc(e.time || 'All day')}</span><span class="tt">${esc(e.title)}</span><span class="br">${esc(e.sub || '')}</span></div>`; }).join('') + '</div></div>';
                    }
                    v.innerHTML = h || '<div class="cal-empty"><i class="bi bi-calendar4"></i>Nothing between these dates.</div>';
                }
                drawMini();
                $('sumTitle').textContent = view === 'month' ? MON[cur.getMonth()] + ' ' + cur.getFullYear() : (view === 'range' ? 'These dates' : 'This ' + view);
                const inView = events.filter(e => view !== 'month' || parse(e.date).getMonth() === cur.getMonth());
                $('calSum').innerHTML = o.summary ? o.summary(inView, from, to) : `<div class="stat"><span>Items</span><b>${inView.length}</b></div>`;
            }
            function drawMini() {
                const f = new Date(mini.getFullYear(), mini.getMonth(), 1), s = add(f, -f.getDay()), [a, b] = range();
                $('miniTitle').textContent = MON[mini.getMonth()] + ' ' + mini.getFullYear();
                const has = new Set(events.map(e => e.date));
                let h = WD.map(w => `<div class="dh">${w[0]}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = add(s, i), k = ymd(d);
                    h += `<button type="button" data-goto="${k}" class="${d.getMonth() !== mini.getMonth() ? 'out ' : ''}${k === today ? 'today ' : ''}${k >= a && k <= b && view !== 'month' ? 'inrange' : ''}">${d.getDate()}${has.has(k) ? '<span class="d"></span>' : ''}</button>`;
                }
                $('mini').innerHTML = h;
            }
            async function load() {
                const [from, to] = range(), my = ++seq;
                $('calMain').classList.add('busy');
                try {
                    const list = await o.load(from, to);
                    if (my !== seq) return;
                    events = (list || []).map((e, i) => Object.assign({ _k: 'e' + i }, e));
                } catch (err) { events = []; }
                $('calMain').classList.remove('busy');
                draw();
            }
            function go(k, v) { cur = parse(k); mini = new Date(cur); if (v) view = v; load(); }
            function step(n) {
                if (view === 'day') cur = add(cur, n); else if (view === 'week') cur = add(cur, 7 * n);
                else if (view === 'range') { const len = Math.round((parse(rTo) - parse(rFrom)) / 864e5) + 1; rFrom = ymd(add(parse(rFrom), n * len)); rTo = ymd(add(parse(rTo), n * len)); $('rFrom').value = rFrom; $('rTo').value = rTo; }
                else cur = new Date(cur.getFullYear(), cur.getMonth() + n, 1);
                mini = new Date(view === 'range' ? parse(rFrom) : cur); load();
            }
            function init(opts) {
                o = opts || {};
                view = o.view || (window.innerWidth < 700 ? 'range' : 'month');
                if (o.date) cur = parse(o.date);
                mini = new Date(cur);
                rFrom = ymd(cur); rTo = ymd(add(cur, 13)); $('rFrom').value = rFrom; $('rTo').value = rTo;
                document.querySelectorAll('.seg button').forEach(b => b.onclick = () => { view = b.dataset.view; if (view === 'range') { mini = parse(rFrom); } load(); });
                $('todayBtn').onclick = () => { cur = new Date(); mini = new Date(); if (view === 'range') { rFrom = ymd(cur); rTo = ymd(add(cur, 13)); $('rFrom').value = rFrom; $('rTo').value = rTo; } load(); };
                $('prevBtn').onclick = () => step(-1); $('nextBtn').onclick = () => step(1);
                $('miniPrev').onclick = () => { mini = new Date(mini.getFullYear(), mini.getMonth() - 1, 1); drawMini(); };
                $('miniNext').onclick = () => { mini = new Date(mini.getFullYear(), mini.getMonth() + 1, 1); drawMini(); };
                ['rFrom', 'rTo'].forEach(id => $(id).onchange = () => { if ($('rFrom').value && $('rTo').value && $('rFrom').value <= $('rTo').value) { rFrom = $('rFrom').value; rTo = $('rTo').value; load(); } });
                $('mini').addEventListener('click', e => { const b = e.target.closest('[data-goto]'); if (b) { cur = parse(b.dataset.goto); if (view === 'range') { const len = Math.round((parse(rTo) - parse(rFrom)) / 864e5); rFrom = b.dataset.goto; rTo = ymd(add(cur, len)); $('rFrom').value = rFrom; $('rTo').value = rTo; } else if (view === 'month') { } load(); } });
                $('calView').addEventListener('click', e => {
                    const ev = e.target.closest('[data-k]'); if (ev && byId[ev.dataset.k]) { o.onEvent && o.onEvent(byId[ev.dataset.k]); return; }
                    const g = e.target.closest('[data-goto]'); if (g) { go(g.dataset.goto, 'day'); return; }
                    const d = e.target.closest('[data-day]'); if (d && o.onDay) o.onDay(d.dataset.day);
                });
                const a = $('calAdd'); if (a) a.onclick = () => o.onAdd && o.onAdd();
                load();
            }
            return { init, reload: load, events: () => events, range };
        })();
        </script>
        JS;
    }
}
