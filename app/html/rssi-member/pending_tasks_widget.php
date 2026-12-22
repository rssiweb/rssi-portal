<?php
/**
 * Header bell: pending tasks for the logged-in user. Included in includes/header.php (inside the header nav).
 * No Bootstrap JS dependency. Data comes from pending_tasks_api.php; task types are defined in pending_tasks_sources.php.
 */
if (!empty($associatenumber) && !defined('PT_WIDGET_DONE')):
    define('PT_WIDGET_DONE', true);
?>
<li class="nav-item pe-2 ptw" id="ptw">
    <button type="button" class="ptw-bell" id="ptwBell" aria-label="Pending tasks" aria-haspopup="true" aria-expanded="false" title="Pending tasks">
        <svg class="ptw-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
        <span class="ptw-badge" id="ptwBadge" hidden></span>
    </button>
    <div class="ptw-panel" id="ptwPanel" hidden>
        <div class="ptw-head">
            <div class="ptw-ttl"><strong>Pending tasks</strong><span class="ptw-total" id="ptwTotal"></span></div>
            <button type="button" class="ptw-refresh" id="ptwRefresh" title="Refresh" aria-label="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
        </div>
        <div class="ptw-body" id="ptwBody"></div>
    </div>
</li>
<style>
    .ptw { position: relative; list-style: none; display: flex; align-items: center; }
    .ptw-bell { position: relative; width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 50%;
        background: transparent; color: #4b5675; cursor: pointer; transition: background .2s, color .2s, transform .1s; }
    .ptw-bell:hover { background: #eef1fb; color: #2f3fd8; }
    .ptw-bell:active { transform: scale(.94); }
    .ptw-bell[aria-expanded="true"] { background: #e6eafc; color: #2f3fd8; }
    .ptw-bell:focus-visible { outline: 2px solid #4154f1; outline-offset: 2px; }
    .ptw-ico { width: 22px; height: 22px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; transform-origin: 50% 8%; }
    .ptw-bell.has-new .ptw-ico { animation: ptw-ring 1.1s ease-in-out .3s 2; }
    @keyframes ptw-ring { 0%,100% { transform: rotate(0) } 15% { transform: rotate(14deg) } 30% { transform: rotate(-12deg) } 45% { transform: rotate(8deg) } 60% { transform: rotate(-5deg) } 75% { transform: rotate(2deg) } }
    .ptw-badge { position: absolute; top: 3px; right: 1px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px;
        background: linear-gradient(135deg, #ff5a5f, #e11d48); color: #fff; font: 700 10.5px/18px system-ui, -apple-system, "Segoe UI", sans-serif; text-align: center;
        box-shadow: 0 0 0 2px #fff, 0 2px 6px rgba(225, 29, 72, .35); animation: ptw-pop .25s ease-out; }
    @keyframes ptw-pop { from { transform: scale(.4); opacity: 0 } to { transform: scale(1); opacity: 1 } }
    /* Seen but still pending: calmer amber badge with the total, so open work never looks like "nothing" */
    .ptw-badge.seen { background: #fbbf24; color: #4a3500; box-shadow: 0 0 0 2px #fff; animation: none; }
    .ptw-panel { position: absolute; right: -8px; top: calc(100% + 10px); width: 390px; max-height: 72vh; background: #fff; border-radius: 16px; border: 1px solid #eceff6;
        box-shadow: 0 18px 48px rgba(16, 24, 64, .16), 0 2px 6px rgba(16, 24, 64, .06); z-index: 1060; display: flex; flex-direction: column; overflow: hidden; font-size: 14px;
        animation: ptw-in .16s ease-out; }
    @keyframes ptw-in { from { opacity: 0; transform: translateY(-6px) } to { opacity: 1; transform: none } }
    .ptw-panel[hidden] { display: none; }
    .ptw-head { display: flex; align-items: center; gap: .5rem; padding: .9rem 1rem .8rem 1.1rem; border-bottom: 1px solid #f0f2f8; }
    .ptw-ttl { flex: 1; display: flex; flex-direction: column; line-height: 1.25; }
    .ptw-ttl strong { color: #18214d; font-size: 15px; }
    .ptw-total { font-size: 12px; color: #7a8299; }
    .ptw-refresh { width: 32px; height: 32px; border-radius: 50%; background: none; border: 0; color: #7a8299; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
    .ptw-refresh:hover { background: #f1f3fa; color: #2f3fd8; }
    .ptw-refresh.spin i { display: inline-block; animation: ptw-spin .8s linear infinite; }
    .ptw-body { overflow-y: auto; padding-bottom: .35rem; }
    .ptw-group { padding: .7rem 1.1rem .3rem; font-size: 11.5px; font-weight: 700; color: #7a8299; text-transform: uppercase; letter-spacing: .05em; display: flex; align-items: center; gap: .45rem; }
    .ptw-group i { font-size: 13px; color: #4154f1; }
    .ptw-group .n { margin-left: auto; font-weight: 600; text-transform: none; letter-spacing: 0; background: #f1f3fa; color: #4b5675; border-radius: 999px; padding: 1px 8px; }
    .ptw-group .n b { color: #e11d48; }
    .ptw-item { display: flex; gap: .65rem; margin: 0 .45rem; width: calc(100% - .9rem); padding: .55rem .65rem; border: 0; border-radius: 10px; background: transparent;
        color: #2b3445; cursor: pointer; text-align: left; font: inherit; transition: background .15s; }
    .ptw-item:hover { background: #f4f6fd; }
    .ptw-item.new { background: #fff6f7; }
    .ptw-item.new:hover { background: #ffecef; }
    .ptw-dot { width: 8px; height: 8px; border-radius: 50%; margin-top: .45rem; flex-shrink: 0; background: transparent; }
    .ptw-item.new .ptw-dot { background: #e11d48; box-shadow: 0 0 0 3px rgba(225, 29, 72, .15); }
    .ptw-t { font-weight: 600; line-height: 1.3; color: #18214d; }
    .ptw-s { font-size: 12.5px; color: #5c6478; line-height: 1.35; }
    .ptw-w { font-size: 11.5px; color: #9aa1b5; margin-top: 1px; }
    .ptw-more { display: block; padding: .3rem 1.1rem .5rem; font-size: 12.5px; color: #4154f1; text-decoration: none; font-weight: 600; }
    .ptw-more:hover { text-decoration: underline; }
    .ptw-empty { padding: 2rem 1rem; text-align: center; color: #7a8299; }
    .ptw-loading { padding: 2.2rem 1rem; display: flex; flex-direction: column; align-items: center; gap: .7rem; color: #7a8299; font-size: 13px; }
    .ptw-spinner { width: 30px; height: 30px; border-radius: 50%; border: 3px solid #e6e9f5; border-top-color: #4154f1; animation: ptw-spin .75s linear infinite; }
    @keyframes ptw-spin { to { transform: rotate(360deg) } }
    @media (prefers-reduced-motion: reduce) { .ptw-bell.has-new .ptw-ico, .ptw-badge, .ptw-panel { animation: none } }
    @media (max-width: 576px) { .ptw-panel { position: fixed; left: 8px; right: 8px; top: 64px; width: auto; } }
</style>
<script>
(function() {
    const root = document.getElementById('ptw');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';
    const bell = document.getElementById('ptwBell'), badge = document.getElementById('ptwBadge'), panel = document.getElementById('ptwPanel'),
        body = document.getElementById('ptwBody'), total = document.getElementById('ptwTotal');
    const api = (q, opts) => fetch('pending_tasks_api.php' + q, Object.assign({ headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' }, opts || {}))
        .then(r => r.ok ? r.json() : null).catch(() => null);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Red badge = new tasks since you last opened the list (count of new).
    // Amber badge = nothing new, but tasks are still pending (count of all pending).
    let lastTotal = 0;
    function setBadge(n, total) {
        if (total === undefined) total = lastTotal;
        lastTotal = total;
        const prev = parseInt(badge.dataset.n || '0', 10);
        const show = v => v > 99 ? '99+' : String(v);
        const plural = (v, w) => v + ' ' + w + (v === 1 ? '' : 's');
        if (n > 0) {
            badge.textContent = show(n); badge.classList.remove('seen'); badge.hidden = false;
            bell.title = plural(n, 'new task') + (total > n ? ' · ' + total + ' pending in all' : '');
            if (n > prev) { bell.classList.remove('has-new'); void bell.offsetWidth; bell.classList.add('has-new'); }
        } else if (total > 0) {
            badge.textContent = show(total); badge.classList.add('seen'); badge.hidden = false;
            bell.classList.remove('has-new');
            bell.title = plural(total, 'pending task') + ' (nothing new)';
        } else {
            badge.hidden = true; badge.classList.remove('seen'); bell.classList.remove('has-new'); bell.title = 'Pending tasks';
        }
        badge.dataset.n = n;
        bell.setAttribute('aria-label', bell.title);
    }
    function refreshBadge() { api('?action=summary').then(d => { if (d && d.success) setBadge(d.new, d.total); }); }

    function go(item) {
        if (item.post) {   // pages that filter with a form: submit one
            const f = document.createElement('form');
            f.method = 'POST'; f.action = item.url; f.style.display = 'none';
            Object.entries(item.post).forEach(([k, v]) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i); });
            document.body.appendChild(f); f.submit();
        } else {
            location.href = item.url;
        }
    }

    function render(d) {
        if (!d || !d.success) { body.innerHTML = '<div class="ptw-empty">Could not load your tasks. Please try again.</div>'; return; }
        total.textContent = d.total ? d.total + ' waiting' + (d.new ? ' · ' + d.new + ' new' : '') : '';
        if (!d.groups.length) { body.innerHTML = '<div class="ptw-empty"><i class="bi bi-check2-circle" style="font-size:28px;color:#198754"></i><br>You\'re all caught up.</div>'; return; }
        body.innerHTML = '';
        d.groups.forEach(g => {
            const h = document.createElement('div');
            h.className = 'ptw-group';
            h.innerHTML = '<i class="bi ' + esc(g.icon) + '"></i> ' + esc(g.label) + '<span class="n">' + g.count + (g.new ? ' · <b>' + g.new + ' new</b>' : '') + '</span>';
            body.appendChild(h);
            g.items.forEach(it => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'ptw-item' + (it.is_new ? ' new' : '');
                b.innerHTML = '<span class="ptw-dot"></span><span><div class="ptw-t">' + esc(it.title) + '</div><div class="ptw-s">' + esc(it.subtitle) + '</div><div class="ptw-w">' + esc(it.when) + '</div></span>';
                b.addEventListener('click', () => go(it));
                body.appendChild(b);
            });
            if (g.count > g.items.length && g.items.length) {
                const m = document.createElement('a');
                m.className = 'ptw-more';
                m.href = g.items[0].post ? g.items[0].url : g.items[0].url.split('?')[0];
                m.textContent = 'See all ' + g.count + ' >';
                body.appendChild(m);
            }
        });
    }

    function open() {
        panel.hidden = false;
        bell.setAttribute('aria-expanded', 'true');
        const rf = document.getElementById('ptwRefresh');
        rf.classList.add('spin');
        if (!body.children.length || body.querySelector('.ptw-empty')) {
            body.innerHTML = '<div class="ptw-loading"><span class="ptw-spinner" role="status" aria-label="Loading"></span>Fetching your tasks...</div>';
        } else {
            body.style.opacity = '.55';
        }
        api('?action=list').then(d => {
            rf.classList.remove('spin'); body.style.opacity = '';
            render(d);
            // Everything shown now counts as seen: the badge goes away until something new arrives
            if (d && d.success) api('', { method: 'POST', body: new URLSearchParams({ action: 'seen' }) }).then(() => setBadge(0, d.total));
        });
    }
    function close() { panel.hidden = true; bell.setAttribute('aria-expanded', 'false'); }

    bell.addEventListener('click', e => { e.stopPropagation(); panel.hidden ? open() : close(); });
    document.getElementById('ptwRefresh').addEventListener('click', e => { e.stopPropagation(); open(); });
    panel.addEventListener('click', e => e.stopPropagation());
    document.addEventListener('click', close);
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });

    refreshBadge();
    setInterval(() => { if (!document.hidden) refreshBadge(); }, 120000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshBadge(); });
})();
</script>
<?php endif; ?>
