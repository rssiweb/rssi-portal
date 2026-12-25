/*
 * RMGrid: a small table helper for portal admin pages (no jQuery, no DataTables).
 * Renders rows from a JS array with search, filters, sorting, paging, row selection and CSV export.
 *
 *   const grid = RMGrid({
 *     el: '#grid', rows: DATA, key: 'id',
 *     columns: [{ label: 'Name', html: r => esc(r.name), sort: r => r.name, csv: r => r.name, cls: 'text-nowrap' }],
 *     select: true, search: '#q', text: r => r.name + ' ' + r.id, filter: r => true,
 *     pageSize: 25, empty: 'Nothing matches.', onChange: grid => {}
 *   });
 *   grid.refresh(); grid.selected (Set of keys); grid.visible(); grid.exportCsv('file', onlySelected)
 */
(function (w) {
    'use strict';
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $ = s => typeof s === 'string' ? document.querySelector(s) : s;

    function RMGrid(o) {
        const box = $(o.el);
        const key = o.key || 'id';
        const cols = o.columns || [];
        const sizes = o.sizes || [25, 50, 100, 500];
        let pageSize = o.pageSize || 25;
        let page = 0;
        let sortCol = -1, sortDir = 1;
        let list = [];
        const selected = new Set();
        const search = o.search ? $(o.search) : null;

        box.classList.add('rmg');
        box.innerHTML = '<div class="table-responsive"><table class="table rmg-tbl mb-0"><thead></thead><tbody></tbody></table></div>' +
            '<div class="rm-empty rmg-empty" hidden><i class="bi bi-search"></i><span></span></div>' +
            '<div class="rmg-foot"><span class="rmg-info"></span><span class="rmg-pager"></span></div>';
        const thead = box.querySelector('thead'), tbody = box.querySelector('tbody');
        const emptyEl = box.querySelector('.rmg-empty'), info = box.querySelector('.rmg-info'), pager = box.querySelector('.rmg-pager');
        emptyEl.querySelector('span').textContent = o.empty || 'Nothing matches these filters.';

        function head() {
            let h = '<tr>';
            if (o.select) h += '<th class="rmg-chk"><input type="checkbox" class="form-check-input" data-all title="Select all that match"></th>';
            cols.forEach((c, i) => {
                const s = c.sort ? ' data-sort="' + i + '" role="button"' : '';
                const arrow = i === sortCol ? (sortDir > 0 ? ' <i class="bi bi-caret-up-fill"></i>' : ' <i class="bi bi-caret-down-fill"></i>') : '';
                h += '<th class="' + (c.hcls || c.cls || '') + '"' + s + (c.title ? ' title="' + esc(c.title) + '"' : '') + '>' + esc(c.label || '') + arrow + '</th>';
            });
            thead.innerHTML = h + '</tr>';
        }

        function compute() {
            const q = search ? search.value.trim().toLowerCase() : '';
            const words = q ? q.split(/\s+/) : [];
            list = o.rows.filter(r => {
                if (o.filter && !o.filter(r)) return false;
                if (!words.length) return true;
                const t = (o.text ? o.text(r) : Object.values(r).join(' ')).toLowerCase();
                return words.every(wd => t.includes(wd));
            });
            if (sortCol >= 0) {
                const f = cols[sortCol].sort;
                list.sort((a, b) => {
                    const x = f(a), y = f(b);
                    if (x == null && y == null) return 0;
                    if (x == null) return 1;
                    if (y == null) return -1;
                    return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true, sensitivity: 'base' })) * sortDir;
                });
            }
            // keep only selections that are still visible
            const keys = new Set(list.map(r => String(r[key])));
            [...selected].forEach(k => { if (!keys.has(k)) selected.delete(k); });
        }

        function body() {
            const pages = Math.max(1, Math.ceil(list.length / pageSize));
            if (page >= pages) page = pages - 1;
            const from = page * pageSize, slice = list.slice(from, from + pageSize);
            const frag = document.createDocumentFragment();
            slice.forEach(r => {
                const tr = document.createElement('tr');
                const k = String(r[key]);
                tr.dataset.key = k;
                if (o.rowClass) tr.className = o.rowClass(r) || '';
                if (selected.has(k)) tr.classList.add('rmg-sel');
                let h = o.select ? '<td class="rmg-chk"><input type="checkbox" class="form-check-input" data-row ' + (selected.has(k) ? 'checked' : '') + '></td>' : '';
                cols.forEach(c => { h += '<td class="' + (c.cls || '') + '">' + (c.html ? c.html(r) : esc(r[c.key])) + '</td>'; });
                tr.innerHTML = h;
                frag.appendChild(tr);
            });
            tbody.replaceChildren(frag);
            emptyEl.hidden = list.length > 0;
            info.textContent = list.length ? (from + 1) + '–' + (from + slice.length) + ' of ' + list.length + (list.length !== o.rows.length ? ' (filtered from ' + o.rows.length + ')' : '') : '';
            pager.innerHTML = list.length > Math.min(...sizes) ?
                '<select class="form-select form-select-sm" data-size>' + sizes.map(s => '<option ' + (s === pageSize ? 'selected' : '') + '>' + s + '</option>').join('') + '</select>' +
                '<button type="button" class="btn btn-sm btn-light" data-pg="-1" ' + (page ? '' : 'disabled') + '><i class="bi bi-chevron-left"></i></button>' +
                '<span class="small">Page ' + (page + 1) + ' of ' + pages + '</span>' +
                '<button type="button" class="btn btn-sm btn-light" data-pg="1" ' + (page < pages - 1 ? '' : 'disabled') + '><i class="bi bi-chevron-right"></i></button>' : '';
            syncAll();
        }

        function syncAll() {
            const all = thead.querySelector('[data-all]');
            if (all) {
                all.checked = list.length > 0 && selected.size === list.length;
                all.indeterminate = selected.size > 0 && selected.size < list.length;
            }
            if (o.onChange) o.onChange(api);
        }

        function refresh(keepPage) {
            if (!keepPage) page = 0;
            compute();
            head();
            body();
        }

        thead.addEventListener('click', e => {
            const th = e.target.closest('[data-sort]');
            if (!th) return;
            const i = +th.dataset.sort;
            if (sortCol === i) sortDir = -sortDir; else { sortCol = i; sortDir = cols[i].desc ? -1 : 1; }
            refresh();
        });
        thead.addEventListener('change', e => {
            if (!e.target.matches('[data-all]')) return;
            list.forEach(r => e.target.checked ? selected.add(String(r[key])) : selected.delete(String(r[key])));
            body();
        });
        tbody.addEventListener('change', e => {
            if (!e.target.matches('[data-row]')) return;
            const tr = e.target.closest('tr');
            e.target.checked ? selected.add(tr.dataset.key) : selected.delete(tr.dataset.key);
            tr.classList.toggle('rmg-sel', e.target.checked);
            syncAll();
        });
        pager.addEventListener('click', e => {
            const b = e.target.closest('[data-pg]');
            if (!b) return;
            page += +b.dataset.pg;
            body();
            box.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
        pager.addEventListener('change', e => {
            if (!e.target.matches('[data-size]')) return;
            pageSize = +e.target.value;
            page = 0;
            body();
        });
        if (search) search.addEventListener('input', () => refresh());

        function csvCell(v) {
            v = String(v == null ? '' : v).replace(/\s+/g, ' ').trim();
            if (/^[=+@]/.test(v) || /^-\D/.test(v)) v = "'" + v;
            return '"' + v.replace(/"/g, '""') + '"';
        }

        const api = {
            refresh,
            selected,
            rows: () => o.rows,
            visible: () => list.slice(),
            chosen: () => list.filter(r => selected.has(String(r[key]))),
            row: k => o.rows.find(r => String(r[key]) === String(k)),
            clearSelection: () => { selected.clear(); body(); },
            exportCsv(name, onlySelected) {
                const rows = onlySelected ? api.chosen() : list;
                if (!rows.length) { alert(onlySelected ? 'No rows are selected.' : 'There are no rows to export.'); return; }
                const ex = (o.csv || cols.filter(c => c.csv).map(c => ({ label: c.label, value: c.csv })));
                const lines = [ex.map(c => csvCell(c.label)).join(',')];
                rows.forEach(r => lines.push(ex.map(c => csvCell(c.value(r))).join(',')));
                const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = name + '_' + new Date().toISOString().slice(0, 10) + '.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(a.href), 1000);
            }
        };
        refresh();
        return api;
    }

    RMGrid.esc = esc;
    w.RMGrid = RMGrid;

    // Styles live here so a page only needs the script
    if (!document.getElementById('rmg-css')) {
        const st = document.createElement('style');
        st.id = 'rmg-css';
        st.textContent = '.rmg-tbl td{vertical-align:middle;font-size:.9rem}.rmg-tbl thead th{white-space:nowrap;font-size:.76rem;text-transform:uppercase;letter-spacing:.03em;color:var(--rm-sub,#6b7280)}' +
            '.rmg-tbl thead th[data-sort]{cursor:pointer;user-select:none}.rmg-tbl thead th[data-sort]:hover{color:var(--rm-ink,#111)}.rmg-chk{width:1%}' +
            '.rmg-tbl tr.rmg-sel td{background:var(--rm-brand-soft,#eef3ff)}.rmg-foot{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-top:10px;font-size:.85rem;color:var(--rm-sub,#6b7280)}' +
            '.rmg-pager{display:flex;gap:6px;align-items:center}.rmg-pager .form-select{width:auto}';
        document.head.appendChild(st);
    }
})(window);
