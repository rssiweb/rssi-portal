<?php
/**
 * Portal assistant: floating chat button + panel. Included once from includes/header.php.
 * No Bootstrap/jQuery dependency (pages use different versions). Talks to chatbot_api.php.
 */
if (!defined('RCB_WIDGET_DONE')) {
    define('RCB_WIDGET_DONE', true);
    $rcbShow = false;
    try {
        require_once __DIR__ . '/chatbot_access.php';
        $rcbShow = !empty($associatenumber) && rcb_assistant_enabled($role ?? '', $filterstatus ?? '');
    } catch (Throwable $e) {
        $rcbShow = false;
    }
    if ($rcbShow):
        $rcbFirst = htmlspecialchars(explode(' ', trim($fullname ?? ''))[0] ?? '', ENT_QUOTES, 'UTF-8');
        $rcbAdmin = ($role ?? '') === 'Admin';
?>
<div id="rcb" class="rcb" data-user="<?= htmlspecialchars($associatenumber, ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" class="rcb-fab" id="rcbFab" aria-label="Open portal assistant" title="Ask the portal assistant">
        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.2 3.6c-.5.4-1.3.1-1.3-.6V16A2.5 2.5 0 0 1 4 13.5v-8Z" fill="currentColor"/><circle cx="9" cy="9.6" r="1.2" fill="#4154f1"/><circle cx="12" cy="9.6" r="1.2" fill="#4154f1"/><circle cx="15" cy="9.6" r="1.2" fill="#4154f1"/></svg>
    </button>
    <section class="rcb-panel" id="rcbPanel" role="dialog" aria-label="Portal assistant" aria-hidden="true">
        <header class="rcb-head">
            <div class="rcb-avatar" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 2l2.4 6.2L21 9.3l-5 4.4 1.5 6.6L12 17l-5.5 3.3L8 13.7 3 9.3l6.6-1.1L12 2z" fill="currentColor"/></svg>
            </div>
            <div class="rcb-title">
                <strong>Portal Assistant</strong>
                <span>Answers based on your access</span>
            </div>
            <?php if (($role ?? '') === 'Admin' && ($filterstatus ?? '') === 'Active'): ?>
            <a class="rcb-icon" href="chatbot_settings.php" title="Assistant settings" aria-label="Assistant settings">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" stroke="currentColor" stroke-width="2"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z" stroke="currentColor" stroke-width="1.6"/></svg>
            </a>
            <?php endif; ?>
            <button type="button" class="rcb-icon" id="rcbClear" title="New conversation" aria-label="New conversation">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M4 12a8 8 0 1 0 2.3-5.6M4 4v4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <button type="button" class="rcb-icon" id="rcbClose" title="Close" aria-label="Close">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </button>
        </header>
        <div class="rcb-body" id="rcbBody" aria-live="polite"></div>
        <form class="rcb-input" id="rcbForm" autocomplete="off">
            <textarea id="rcbText" class="no-refiner" rows="1" maxlength="1000" placeholder="Ask me about the portal or your records" aria-label="Your question"></textarea>
            <button type="submit" id="rcbSend" aria-label="Send" title="Send">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M4 12l16-8-6 16-2.5-6.5L4 12z" fill="currentColor"/></svg>
            </button>
        </form>
        <div class="rcb-foot">AI answers can be wrong; check important details on the page. Chats are saved to improve the assistant.</div>
    </section>
</div>
<style>
    .rcb { --rcb-blue: #4154f1; --rcb-navy: #012970; font-family: "Nunito", "Segoe UI", system-ui, sans-serif; font-size: 14px; line-height: 1.45; }
    .rcb *, .rcb *::before, .rcb *::after { box-sizing: border-box; }
    .rcb-fab { position: fixed; right: 18px; bottom: 70px; z-index: 1055; width: 54px; height: 54px; border-radius: 50%; border: 0; color: #fff; cursor: pointer;
        background: linear-gradient(135deg, var(--rcb-blue), var(--rcb-navy)); box-shadow: 0 6px 18px rgba(1, 41, 112, .35); display: flex; align-items: center; justify-content: center; transition: transform .15s, box-shadow .15s; }
    .rcb-fab:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(1, 41, 112, .4); }
    .rcb.open .rcb-fab { transform: scale(.9); opacity: 0; pointer-events: none; }
    .rcb-panel { position: fixed; right: 18px; bottom: 18px; z-index: 1056; width: 380px; max-width: calc(100vw - 24px); height: 580px; max-height: calc(100vh - 90px);
        background: #fff; border-radius: 16px; box-shadow: 0 18px 50px rgba(1, 41, 112, .25); display: flex; flex-direction: column; overflow: hidden;
        opacity: 0; transform: translateY(16px) scale(.98); pointer-events: none; transition: opacity .18s, transform .18s; }
    .rcb.open .rcb-panel { opacity: 1; transform: none; pointer-events: auto; }
    .rcb-head { display: flex; align-items: center; gap: .6rem; padding: .8rem .8rem .8rem 1rem; color: #fff; background: linear-gradient(135deg, var(--rcb-blue), var(--rcb-navy)); }
    .rcb-avatar { width: 34px; height: 34px; border-radius: 50%; background: rgba(255,255,255,.18); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .rcb-title { flex: 1; display: flex; flex-direction: column; min-width: 0; }
    .rcb-title strong { font-size: 15px; }
    .rcb-title span { font-size: 12px; opacity: .8; }
    .rcb-icon { background: transparent; border: 0; color: #fff; opacity: .85; width: 32px; height: 32px; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; }
    .rcb-icon:hover { opacity: 1; background: rgba(255,255,255,.15); }
    .rcb-body { flex: 1; overflow-y: auto; padding: 1rem; background: #f6f9ff; display: flex; flex-direction: column; gap: .65rem; }
    .rcb-msg { max-width: 88%; padding: .6rem .8rem; border-radius: 14px; word-wrap: break-word; overflow-wrap: anywhere; }
    .rcb-msg.bot { align-self: flex-start; background: #fff; border: 1px solid #e6ebf5; border-bottom-left-radius: 4px; color: #2b3445; }
    .rcb-msg.user { align-self: flex-end; background: var(--rcb-blue); color: #fff; border-bottom-right-radius: 4px; white-space: pre-wrap; }
    .rcb-msg.err { background: #fff4f4; border-color: #f5c2c7; color: #842029; }
    .rcb-msg p { margin: 0 0 .45rem; } .rcb-msg p:last-child { margin-bottom: 0; }
    .rcb-msg ul, .rcb-msg ol { margin: .2rem 0 .45rem; padding-left: 1.2rem; } .rcb-msg li { margin: .1rem 0; }
    .rcb-msg a { color: var(--rcb-blue); font-weight: 600; text-decoration: underline; }
    .rcb-msg code { background: #eef1fb; padding: 0 .25rem; border-radius: 4px; font-size: 12.5px; }
    .rcb-msg table { border-collapse: collapse; margin: .3rem 0; font-size: 12.5px; width: 100%; }
    .rcb-msg th, .rcb-msg td { border: 1px solid #e6ebf5; padding: .2rem .35rem; text-align: left; }
    .rcb-msg th { background: #f1f4fc; }
    .rcb-body > * { flex-shrink: 0; }
    .rcb-card { align-self: stretch; background: #fff; border: 1px solid #cfd8f6; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 8px rgba(1,41,112,.06); }
    .rcb-card-head { background: #eef1ff; color: var(--rcb-navy); font-weight: 700; padding: .5rem .8rem; font-size: 13px; display: flex; align-items: center; gap: .4rem; }
    .rcb-card dl { margin: 0; padding: .5rem .8rem; display: grid; grid-template-columns: max-content 1fr; gap: .25rem .75rem; font-size: 13px; }
    .rcb-card dt { color: #6c7690; font-weight: 600; }
    .rcb-card dd { margin: 0; color: #2b3445; white-space: pre-wrap; overflow-wrap: anywhere; }
    .rcb-card-note { font-size: 12px; color: #6c7690; padding: 0 .8rem .4rem; }
    .rcb-card-actions { display: flex; gap: .5rem; padding: .55rem .8rem .7rem; border-top: 1px solid #eef1f7; }
    .rcb-card-actions button { border-radius: 8px; padding: .4rem .8rem; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid transparent; }
    .rcb-btn-ok { background: #198754; color: #fff; flex: 1; }
    .rcb-btn-ok:hover { background: #157347; }
    .rcb-btn-no { background: #fff; color: #6c7690; border-color: #d6ddef !important; }
    .rcb-card-actions button:disabled { opacity: .55; cursor: default; }
    .rcb-card-state { font-size: 12.5px; font-weight: 600; padding: .5rem .8rem .7rem; border-top: 1px solid #eef1f7; }
    .rcb-card-state.done { color: #198754; } .rcb-card-state.off { color: #8a93a8; }
    .rcb-chips { display: flex; flex-wrap: wrap; gap: .4rem; }
    .rcb-chip { border: 1px solid #cfd8f6; background: #fff; color: var(--rcb-navy); border-radius: 999px; padding: .3rem .7rem; font-size: 12.5px; cursor: pointer; transition: all .12s; font-family: inherit; }
    .rcb-chip:hover { background: #eef1ff; border-color: var(--rcb-blue); }
    .rcb-typing { display: inline-flex; gap: 4px; align-items: center; padding: .2rem 0; }
    .rcb-typing i { width: 7px; height: 7px; border-radius: 50%; background: #9aa6c6; animation: rcbDot 1s infinite ease-in-out; }
    .rcb-typing i:nth-child(2) { animation-delay: .15s; } .rcb-typing i:nth-child(3) { animation-delay: .3s; }
    @keyframes rcbDot { 0%, 80%, 100% { transform: translateY(0); opacity: .5; } 40% { transform: translateY(-4px); opacity: 1; } }
    .rcb-input { display: flex; align-items: flex-end; gap: .5rem; padding: .65rem; border-top: 1px solid #e6ebf5; background: #fff; margin: 0; }
    .rcb-input textarea { flex: 1; resize: none; border: 1px solid #d6ddef; border-radius: 12px; padding: .55rem .75rem; font: inherit; max-height: 110px; outline: none; color: #2b3445; background: #fff; }
    .rcb-input textarea:focus { border-color: var(--rcb-blue); box-shadow: 0 0 0 3px rgba(65, 84, 241, .12); }
    .rcb-input button { width: 40px; height: 40px; border-radius: 12px; border: 0; background: var(--rcb-blue); color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .rcb-input button:disabled { opacity: .5; cursor: default; }
    .rcb-foot { font-size: 11px; color: #8a93a8; text-align: center; padding: 0 .8rem .5rem; background: #fff; }
    @media (max-width: 480px) { .rcb-panel { right: 0; bottom: 0; width: 100vw; max-width: 100vw; height: 100vh; max-height: 100vh; border-radius: 0; } }
    @media print { .rcb { display: none !important; } }
</style>
<script>
(function () {
    const root = document.getElementById('rcb');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';
    if (root.parentElement !== document.body) document.body.appendChild(root);   // keep out of the header's stacking context

    const fab = document.getElementById('rcbFab'), panel = document.getElementById('rcbPanel'), body = document.getElementById('rcbBody');
    const form = document.getElementById('rcbForm'), text = document.getElementById('rcbText'), send = document.getElementById('rcbSend');
    const KEY = 'rcbChat_' + root.dataset.user;
    const firstName = <?= json_encode($rcbFirst) ?>;
    const suggestions = <?= json_encode($rcbAdmin
        ? ['What is waiting for my approval?', 'How many active associates do we have?', 'Apply for leave', 'How do I apply for reimbursement?']
        : ["What's my leave balance?", 'Apply for leave', 'Show my attendance this month', 'How do I apply for reimbursement?']) ?>;
    let history = [];
    let busy = false;
    try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch (e) { history = []; }
    const save = () => { try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-30))); } catch (e) {} };

    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // Small, safe markdown: escape first, then bold/italic/code/links/lists/tables
    function md(src) {
        const inline = t => esc(t)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
            .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (m, label, url) => {
                const ok = /^[a-z0-9_\-]+\.php([?#][^"'<>\s]*)?$/i.test(url) || /^https:\/\/[^"'<>\s]+$/i.test(url);
                return ok ? '<a href="' + url + '"' + (url.startsWith('http') ? ' target="_blank" rel="noopener"' : '') + '>' + label + '</a>' : label;
            });
        const lines = String(src).replace(/\r/g, '').split('\n');
        let html = '', list = null, table = [];
        const flushList = () => { if (list) { html += '</' + list + '>'; list = null; } };
        const flushTable = () => {
            if (!table.length) return;
            const rows = table.filter(r => !/^\s*\|?\s*:?-{2,}/.test(r)).map(r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => inline(c.trim())));
            html += '<table>' + rows.map((r, i) => '<tr>' + r.map(c => i === 0 ? '<th>' + c + '</th>' : '<td>' + c + '</td>').join('') + '</tr>').join('') + '</table>';
            table = [];
        };
        for (const line of lines) {
            if (/^\s*\|.*\|\s*$/.test(line)) { flushList(); table.push(line); continue; }
            flushTable();
            let m;
            if ((m = line.match(/^\s*[-*\u2022]\s+(.*)/))) { if (list !== 'ul') { flushList(); html += '<ul>'; list = 'ul'; } html += '<li>' + inline(m[1]) + '</li>'; }
            else if ((m = line.match(/^\s*\d+[.)]\s+(.*)/))) { if (list !== 'ol') { flushList(); html += '<ol>'; list = 'ol'; } html += '<li>' + inline(m[1]) + '</li>'; }
            else if (/^\s*#{1,6}\s+/.test(line)) { flushList(); html += '<p><strong>' + inline(line.replace(/^\s*#+\s+/, '')) + '</strong></p>'; }
            else if (line.trim() === '') { flushList(); }
            else { flushList(); html += '<p>' + inline(line) + '</p>'; }
        }
        flushList(); flushTable();
        return html;
    }

    function bubble(role, content, isErr) {
        const div = document.createElement('div');
        div.className = 'rcb-msg ' + (role === 'user' ? 'user' : 'bot') + (isErr ? ' err' : '');
        if (role === 'user') div.textContent = content; else div.innerHTML = md(content);
        body.appendChild(div);
        body.scrollTop = body.scrollHeight;
        return div;
    }

    function card(c, idx) {
        const box = document.createElement('div');
        box.className = 'rcb-card';
        const head = document.createElement('div');
        head.className = 'rcb-card-head';
        head.textContent = 'Please check: ' + c.title;
        box.appendChild(head);
        const dl = document.createElement('dl');
        (c.rows || []).forEach(r => {
            const dt = document.createElement('dt'); dt.textContent = r[0];
            const dd = document.createElement('dd'); dd.textContent = r[1];
            dl.appendChild(dt); dl.appendChild(dd);
        });
        box.appendChild(dl);
        (c.notes || []).forEach(n => { const p = document.createElement('div'); p.className = 'rcb-card-note'; p.textContent = n; box.appendChild(p); });
        if (c.state) {
            const st = document.createElement('div');
            st.className = 'rcb-card-state ' + (c.state === 'submitted' ? 'done' : 'off');
            st.textContent = c.state === 'submitted' ? 'Submitted' : (c.state === 'cancelled' ? 'Cancelled' : 'Not submitted');
            box.appendChild(st);
        } else {
            const act = document.createElement('div');
            act.className = 'rcb-card-actions';
            const ok = document.createElement('button'); ok.type = 'button'; ok.className = 'rcb-btn-ok'; ok.textContent = 'Confirm & submit';
            const no = document.createElement('button'); no.type = 'button'; no.className = 'rcb-btn-no'; no.textContent = 'Cancel';
            act.appendChild(ok); act.appendChild(no);
            box.appendChild(act);
            const decide = async (cancel) => {
                if (busy) return;
                busy = true; ok.disabled = no.disabled = true; send.disabled = true;
                ok.textContent = cancel ? 'Confirm & submit' : 'Submitting...';
                let data;
                try {
                    const res = await fetch('chatbot_api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'fetch' },
                        body: JSON.stringify({ confirm_token: c.token, cancel: cancel, page: location.pathname.split('/').pop() }) });
                    data = await res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' }));
                } catch (e) { data = { success: false, message: 'Network error. Nothing was submitted; please try again.' }; }
                busy = false; send.disabled = false;
                if (!data.success && !data.cancelled && /network/i.test(data.message || '')) {   // allow a retry
                    ok.disabled = no.disabled = false; ok.textContent = 'Confirm & submit';
                    bubble('bot', data.message, true); return;
                }
                c.state = data.success ? 'submitted' : (data.cancelled ? 'cancelled' : 'failed');
                if (history[idx]) history[idx].card = c;
                const text = data.success ? data.answer : data.message;
                history.push({ role: 'assistant', text: text, err: !data.success && !data.cancelled });
                save();
                render();
            };
            ok.addEventListener('click', () => decide(false));
            no.addEventListener('click', () => decide(true));
        }
        body.appendChild(box);
        body.scrollTop = body.scrollHeight;
    }

    function welcome() {
        body.innerHTML = '';
        bubble('bot', 'Hi' + (firstName ? ' ' + firstName : '') + '! I can answer questions about the portal and your records (leave, attendance, claims, payslips, goal sheets and more), and help you apply for leave, raise an attendance exception or a support ticket, or redeem gems.');
        const chips = document.createElement('div');
        chips.className = 'rcb-chips';
        suggestions.forEach(s => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'rcb-chip'; b.textContent = s;
            b.addEventListener('click', () => ask(s));
            chips.appendChild(b);
        });
        body.appendChild(chips);
    }

    function render() {
        welcome();
        history.forEach((h, i) => h.role === 'card' ? card(h.card, i) : bubble(h.role, h.text, h.err));
    }

    function open() { root.classList.add('open'); panel.setAttribute('aria-hidden', 'false'); setTimeout(() => text.focus(), 150); try { sessionStorage.setItem(KEY + '_open', '1'); } catch (e) {} }
    function close() { root.classList.remove('open'); panel.setAttribute('aria-hidden', 'true'); try { sessionStorage.removeItem(KEY + '_open'); } catch (e) {} }

    async function ask(q) {
        q = (q || '').trim();
        if (!q || busy) return;
        busy = true; send.disabled = true;
        const prior = history.filter(h => !h.err && h.role !== 'card').map(h => ({ role: h.role, text: h.text }));
        history.push({ role: 'user', text: q }); save();
        bubble('user', q);
        text.value = ''; autosize();
        const typing = bubble('bot', '');
        typing.innerHTML = '<span class="rcb-typing" aria-label="Thinking"><i></i><i></i><i></i></span>';
        try {
            const res = await fetch('chatbot_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'fetch' },
                body: JSON.stringify({ message: q, history: prior, page: location.pathname.split('/').pop() })
            });
            const data = await res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' }));
            typing.remove();
            if (data.success) {
                history.push({ role: 'assistant', text: data.answer }); bubble('bot', data.answer);
                if (data.card) {
                    history.forEach(h => { if (h.role === 'card' && !h.card.state) h.card.state = 'replaced'; });   // only the newest card can be submitted
                    history.push({ role: 'card', card: data.card }); save(); render();
                }
            }
            else { history.push({ role: 'assistant', text: data.message || 'Something went wrong.', err: true }); bubble('bot', data.message || 'Something went wrong.', true); }
        } catch (e) {
            typing.remove();
            history.push({ role: 'assistant', text: 'Network error. Please check your connection and try again.', err: true });
            bubble('bot', 'Network error. Please check your connection and try again.', true);
        }
        save();
        busy = false; send.disabled = false; text.focus();
    }

    function autosize() { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight, 110) + 'px'; }

    fab.addEventListener('click', open);
    document.getElementById('rcbClose').addEventListener('click', close);
    document.getElementById('rcbClear').addEventListener('click', () => { history = []; save(); welcome(); text.focus(); });
    form.addEventListener('submit', e => { e.preventDefault(); ask(text.value); });
    text.addEventListener('input', autosize);
    text.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(text.value); } });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && root.classList.contains('open')) close(); });

    render();
    try { if (sessionStorage.getItem(KEY + '_open')) open(); } catch (e) {}
})();
</script>
<?php
    endif;
}
