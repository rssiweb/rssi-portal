/*
 * Official Academic Performance Review – Word (.docx) and PDF, made in the browser from REPORT
 * (rssi-member/performance_report.php). Letterhead with img/logo_bg.png, reference block, numbered sections,
 * class chart, action plan (plus the AI suggestions when the user chose to include them), sign-off,
 * an annexure with the names of students needing support, and "Page X of Y" in the footer.
 */
(function () {
    if (typeof REPORT === 'undefined' || !REPORT) return;
    const R = REPORT, M = R.meta, K = R.kpi;
    const ORG = {
        name: 'Rina Shiksha Sahayak Foundation',
        sub: '(Comprising RSSI NGO and Kalpana Buds School)',
        reg: 'Section 8 non-profit company · Registered under Sections 12A and 80G of the Income Tax Act',
        addr: 'Regd. office: 1074/801 Jhapetapur, Backside of Municipality, West Medinipur, West Bengal 721301',
        contact: 'Phone: +91 7980168159 / 9717445551 · Email: info@rssi.in · Website: www.rssi.in',
    };
    const NAVY = '1F3B73', FILL = 'EEF2F9', LINE = 'CFD6E2';
    const f2 = v => (v === null || v === undefined || v === '') ? '–' : Number(v).toFixed(2) + '%';
    const f1 = v => (v === null || v === undefined || v === '') ? '–' : Number(v).toFixed(1) + '%';
    const delta = (a, b) => (a === null || b === null || a === undefined || b === undefined) ? '–' : (Math.abs(a - b) < 0.005 ? 'No change' : (a - b > 0 ? '+' : '-') + Math.abs(a - b).toFixed(2));
    const rankTxt = r => String(r).replace(/(\d+)(ST|ND|RD|TH)$/i, (m, n, x) => n + x.toLowerCase());
    const title = 'Academic Performance Review';
    const subtitle = `${M.exam} Examination · Academic Year ${M.year}`;
    const fileName = ext => `Performance_Review_${M.exam}_${M.year}_${M.location}`.replace(/[^A-Za-z0-9_-]+/g, '_') + '.' + ext;
    const useAi = () => { const c = document.getElementById('prAiInclude'); return (typeof AI !== 'undefined') && AI && (!c || c.checked) ? AI : null; };

    // ---------- the content, shared by Word and PDF ----------
    function content() {
        const prevTxt = M.prev ? M.prev : null;
        const summary = `A total of ${K.appeared} students appeared in the ${M.exam} Examination ${M.year} (${M.location}). `
            + `${K.pass} passed and ${K.fail} scored below the pass mark, a pass rate of ${f2(K.pass_pct)}. The average score was ${f2(K.avg)}`
            + (K.prev_avg !== null ? `, ${K.avg >= K.prev_avg ? 'up' : 'down'} ${Math.abs(K.avg - K.prev_avg).toFixed(2)} points from the ${prevTxt} Examination` : '')
            + `. ${K.distinction} student${K.distinction === 1 ? '' : 's'} scored 75% or above`
            + (K.compared ? `, and ${K.improved} of the ${K.compared} students who sat both examinations improved their score.` : '.');
        const keyRows = [['Indicator', 'This examination', prevTxt ? prevTxt : 'Previous', 'Change'],
            ['Students appeared', String(K.appeared), K.appeared_diff !== null ? String(K.appeared - K.appeared_diff) : '–', K.appeared_diff !== null ? (K.appeared_diff === 0 ? 'No change' : (K.appeared_diff > 0 ? '+' : '-') + Math.abs(K.appeared_diff)) : '–'],
            ['Average score', f2(K.avg), f2(K.prev_avg), delta(K.avg, K.prev_avg)],
            ['Pass rate', f2(K.pass_pct), '–', '–'],
            ['Passed / below pass mark', `${K.pass} / ${K.fail}`, '–', '–'],
            ['Distinction (75% and above)', String(K.distinction), '–', '–'],
            ['Students who improved', K.compared ? `${K.improved} of ${K.compared}` : '–', '–', '–']];
        const genderRows = [['Group', 'Appeared', 'Passed', 'Below pass mark', 'Pass rate'],
            ...R.gender.map(g => [g[0] === 'Male' ? 'Boys' : g[0] === 'Female' ? 'Girls' : 'Other / not recorded', String(g[1]), g[2] === null ? '–' : String(g[2]), g[3] === null ? '–' : String(g[3]), g[4] === null ? '–' : f1(g[4])])];
        const ruleBy = Object.fromEntries((R.grade_rules || []).map(r => [r[0], r]));
        const totalG = R.grades.reduce((s, g) => s + g[1], 0) || 1;
        const gradeRows = [['Grade', 'Description', 'Range', 'Students', 'Share'],
            ...R.grades.map(g => { const r = ruleBy[g[0]]; return [g[0], r ? r[1] : '', r ? `${r[2]}–${r[3]}%` : '', String(g[1]), f1(g[1] / totalG * 100)]; })];
        const classRows = [['Class', 'Students', 'Average', prevTxt ? prevTxt : 'Previous', 'Pass rate', 'Improved', 'Status'],
            ...R.classes.map(c => [c.class, String(c.appeared), f2(c.avg), f2(c.prev), f1(c.pass), c.improved === null ? '–' : f1(c.improved), c.status])];
        const focus = R.subjects.filter(s => s[3] < 60);
        const focusRows = [['Class', 'Subject', 'Students', 'Average', 'Highest', 'Pass rate'], ...focus.map(s => [s[0], s[1], String(s[2]), f2(s[3]), f2(s[4]), f1(s[5])])];
        const topRows = [['Class', 'Rank', 'Student', 'Score']];
        R.classes.forEach(c => (c.top || []).filter(t => t.rank_label !== 'X').forEach(t => topRows.push([c.class, rankTxt(t.rank_label), `${t.name} (${t.student_id})`, t.percentage])));
        const supportRows = [['Class', 'Below pass mark', `Within ${M.border_band} points of it`, 'Subjects to re-teach'],
            ...R.classes.map(c => [c.class, String(c.failed.length), String(c.border.length), c.weak && Object.keys(c.weak).length ? Object.entries(c.weak).map(([s, v]) => `${s} (${Number(v).toFixed(1)}%)`).join(', ') : 'None below 60%'])];
        const annexRows = [['Class', 'Student', 'ID', 'Score', 'Lowest subject', 'Group']];
        R.classes.forEach(c => { c.failed.forEach(s => annexRows.push([c.class, s.name, s.id, f2(s.pct), s.low, 'Below pass mark'])); c.border.forEach(s => annexRows.push([c.class, s.name, s.id, f2(s.pct), s.low, 'Close to pass mark'])); });
        return { summary, keyRows, genderRows, gradeRows, classRows, focus, focusRows, topRows, supportRows, annexRows, ai: useAi() };
    }

    // ---------- helpers ----------
    const loadScript = src => new Promise((ok, no) => { if (document.querySelector(`script[src="${src}"]`)) return ok(); const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = no; document.head.appendChild(s); });
    const save = (blob, name) => { const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 800); };
    let logo = null;
    const getLogo = () => logo ? Promise.resolve(logo) : fetch('../img/logo_bg.png').then(r => r.ok ? r.blob() : null).then(b => !b ? null : new Promise(ok => {
        const fr = new FileReader(); fr.onload = () => { const img = new Image(); img.onload = () => ok(logo = { url: fr.result, w: img.naturalWidth, h: img.naturalHeight, blob: b }); img.onerror = () => ok(null); img.src = fr.result; }; fr.readAsDataURL(b);
    })).catch(() => null);
    // the class chart as a white-background PNG
    function chartImage() {
        const ch = (window.prCharts || [])[0];
        if (!ch || !ch.canvas || !ch.canvas.width) return null;
        const c = document.createElement('canvas'); c.width = ch.canvas.width; c.height = ch.canvas.height;
        const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(ch.canvas, 0, 0);
        return { url: c.toDataURL('image/png'), w: c.width, h: c.height };
    }
    const dataUrlToBuf = u => { const b = atob(u.split(',')[1]); const a = new Uint8Array(b.length); for (let i = 0; i < b.length; i++) a[i] = b.charCodeAt(i); return a.buffer; };

    // ---------- Word ----------
    async function makeDocx() {
        await loadScript('https://cdn.jsdelivr.net/npm/docx@8.5.0/build/index.umd.js');
        const D = window.docx;
        const { Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, AlignmentType, BorderStyle, ImageRun, ShadingType, PageBreak, Footer, PageNumber, VerticalAlign, TabStopType, LevelFormat } = D;
        const c = content(), lg = await getLogo(), chart = chartImage();
        const FONT = 'Calibri';
        const t = (s, o = {}) => new TextRun({ text: String(s ?? ''), font: FONT, size: o.size || 20, bold: !!o.bold, italics: !!o.italics, color: o.color, characterSpacing: o.spacing });
        const p = (runs, o = {}) => new Paragraph({ children: Array.isArray(runs) ? runs : [t(runs, o)], alignment: o.align, spacing: { before: o.before ?? 0, after: o.after ?? 80, line: o.line }, keepNext: o.keepNext, numbering: o.bullet ? { reference: 'bul', level: 0 } : undefined });
        const B = { style: BorderStyle.SINGLE, size: 4, color: LINE }, NB = { style: BorderStyle.NONE, size: 0, color: 'FFFFFF' };
        const grid = { top: B, bottom: B, left: B, right: B, insideHorizontal: B, insideVertical: B };
        const none = { top: NB, bottom: NB, left: NB, right: NB, insideHorizontal: NB, insideVertical: NB };
        const cell = (s, o = {}) => new TableCell({ children: [new Paragraph({ children: [t(s, { bold: o.bold, size: o.size || 18, color: o.color })], alignment: o.center ? AlignmentType.CENTER : (o.right ? AlignmentType.RIGHT : AlignmentType.LEFT) })],
            shading: o.fill ? { type: ShadingType.CLEAR, color: 'auto', fill: o.fill } : undefined, verticalAlign: VerticalAlign.CENTER,
            margins: { top: 70, bottom: 70, left: 110, right: 110 }, width: o.w ? { size: o.w, type: WidthType.PERCENTAGE } : undefined, columnSpan: o.span });
        // a table with a shaded header row that repeats on every page; numbers centred
        const table = (rows, o = {}) => new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: grid,
            rows: rows.map((r, ri) => new TableRow({ tableHeader: ri === 0, cantSplit: true, children: r.map((v, ci) => cell(v, { bold: ri === 0, fill: ri === 0 ? FILL : (o.zebra && ri % 2 === 0 ? 'FAFBFD' : undefined), color: ri === 0 ? NAVY : undefined,
                center: (o.center || []).includes(ci), w: o.widths ? o.widths[ci] : undefined, size: o.size })) })) });
        let sec = 0;
        const h1 = s => new Paragraph({ keepNext: true, spacing: { before: 280, after: 120 }, border: { bottom: { style: BorderStyle.SINGLE, size: 6, color: LINE, space: 3 } }, children: [t(`${++sec}.  ${s}`, { bold: true, size: 24, color: NAVY })] });
        const h2 = s => new Paragraph({ keepNext: true, spacing: { before: 180, after: 70 }, children: [t(s, { bold: true, size: 21, color: '1F2937' })] });
        const note = s => p([t(s, { italics: true, size: 17, color: '6B7280' })], { before: 60 });

        // letterhead
        const logoBuf = lg ? await lg.blob.arrayBuffer() : null;
        const lh = new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: { ...none, bottom: { style: BorderStyle.DOUBLE, size: 6, color: NAVY } },
            rows: [new TableRow({ children: [
                new TableCell({ width: { size: 18, type: WidthType.PERCENTAGE }, verticalAlign: VerticalAlign.CENTER, margins: { bottom: 120 }, children: [new Paragraph({ children: logoBuf ? [new ImageRun({ data: logoBuf, transformation: { width: Math.round(64 * lg.w / lg.h), height: 64 } })] : [t('RSSI', { bold: true, size: 36, color: NAVY })] })] }),
                new TableCell({ width: { size: 82, type: WidthType.PERCENTAGE }, verticalAlign: VerticalAlign.CENTER, margins: { bottom: 120 }, children: [
                    p([t(ORG.name, { bold: true, size: 30, color: NAVY })], { align: AlignmentType.RIGHT, after: 20 }),
                    p([t(ORG.sub, { bold: true, size: 18, color: '374151' })], { align: AlignmentType.RIGHT, after: 20 }),
                    p([t(ORG.reg, { size: 14, color: '4B5563' })], { align: AlignmentType.RIGHT, after: 10 }),
                    p([t(ORG.addr, { size: 14, color: '4B5563' })], { align: AlignmentType.RIGHT, after: 10 }),
                    p([t(ORG.contact, { size: 14, color: '4B5563' })], { align: AlignmentType.RIGHT, after: 0 })] })] })] });
        const titleBlock = [
            p([t(title.toUpperCase(), { bold: true, size: 32, color: NAVY, spacing: 40 })], { align: AlignmentType.CENTER, before: 300, after: 40 }),
            p([t(subtitle, { size: 22, color: '374151' })], { align: AlignmentType.CENTER, after: 220 }),
            new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: grid, rows: [
                ['Reference no.', M.ref, 'Date of issue', M.generated],
                ['Centre', M.location, 'Compared with', M.prev ? `${M.prev} Examination ${M.year}` : 'First examination of the year'],
                ['Prepared by', M.by || '–', 'Pass mark', `Above ${Number(M.pass_mark).toFixed(2)}%`],
            ].map(r => new TableRow({ children: r.map((v, i) => cell(v, { bold: i % 2 === 0, fill: i % 2 === 0 ? FILL : undefined, color: i % 2 === 0 ? NAVY : undefined, w: i % 2 === 0 ? 17 : 33 })) })) }),
        ];

        const body = [lh, ...titleBlock];
        body.push(h1('Executive summary'), p(c.summary, { line: 300 }), table(c.keyRows, { center: [1, 2, 3], widths: [40, 20, 20, 20] }));
        body.push(h1('Results by gender'), table(c.genderRows, { center: [1, 2, 3, 4], widths: [32, 17, 17, 17, 17] }));
        body.push(h1('Grade distribution'), table(c.gradeRows, { center: [0, 2, 3, 4], widths: [12, 38, 18, 16, 16] }));
        body.push(h1('Class-wise performance'), table(c.classRows, { center: [1, 2, 3, 4, 5], widths: [18, 11, 13, 13, 12, 12, 21], zebra: true }));
        if (chart) body.push(new Paragraph({ alignment: AlignmentType.CENTER, spacing: { before: 160, after: 40 }, keepNext: true, children: [new ImageRun({ data: dataUrlToBuf(chart.url), transformation: { width: 520, height: Math.round(520 * chart.h / chart.w) } })] }),
            p([t('Figure 1: Class average and pass rate' + (M.prev ? ` (compared with ${M.prev})` : ''), { italics: true, size: 17, color: '6B7280' })], { align: AlignmentType.CENTER }));
        body.push(h1('Subjects needing attention'), c.focus.length ? table(c.focusRows, { center: [2, 3, 4, 5], widths: [18, 26, 12, 14, 14, 16] }) : p('No subject has a class average below 60%.'),
            note('A subject is marked for attention when the class average is below 60%.'));
        body.push(h1('Top performers'), c.topRows.length > 1 ? table(c.topRows, { center: [1, 3], widths: [20, 12, 50, 18] }) : p('No student scored 75% or above.'), note('Ranks are given only to students scoring 75% or above.'));
        body.push(h1('Students needing support'), table(c.supportRows, { center: [1, 2], widths: [18, 16, 20, 46] }), note('Names are listed in Annexure A.'));

        // strategy
        body.push(h1('Strategy and action plan'));
        body.push(h2(`Priorities for ${M.next}`), ...R.priorities.map(x => p(x, { bullet: true, after: 50 })));
        R.classes.forEach(cl => {
            body.push(h2(`${cl.class} – ${cl.status}`),
                p([t('Target for ' + M.next + ': ', { bold: true, size: 19 }), t(`average ${cl.target_avg}% (now ${f2(cl.avg)}), pass rate ${cl.target_pass}% (now ${f1(cl.pass)}).`, { size: 19 })], { after: 50 }),
                ...cl.actions.map(a => p(a, { bullet: true, after: 40 })));
        });
        if (c.ai) {
            body.push(h2('Additional suggestions (prepared with AI assistance and reviewed by the centre)'));
            if (c.ai.summary) body.push(p(c.ai.summary, { line: 280 }));
            (c.ai.school_priorities || []).forEach(x => body.push(p(x, { bullet: true, after: 40 })));
            (c.ai.classes || []).forEach(cl => {
                if (!(cl.actions || []).length) return;
                body.push(p([t(cl.class, { bold: true, size: 20, color: NAVY }), t(cl.goal ? '  –  ' + cl.goal : '', { size: 18, color: '4B5563' })], { before: 120, after: 50, keepNext: true }),
                    table([['Action', 'Responsibility', 'Timeline'], ...cl.actions.map(a => [a.action, a.who, a.when])], { widths: [60, 22, 18] }));
                if (cl.check) body.push(note('Monitoring: ' + cl.check));
            });
            if (c.ai.parents) body.push(p([t('Working with parents: ', { bold: true, size: 19 }), t(c.ai.parents, { size: 19 })], { before: 120 }));
            (c.ai.monitoring || []).forEach(x => body.push(p(x, { bullet: true, after: 40 })));
        }

        // sign-off
        body.push(h1('Review and approval'),
            table([['Class', "Class teacher's name", 'Signature', 'Date'], ...R.classes.map(cl => [cl.class, cl.teacher || '', '', ''])], { widths: [18, 34, 30, 18] }),
            p('', { after: 200 }),
            new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: none, rows: [new TableRow({ cantSplit: true, children: ['Centre In-charge', 'Director'].map(role => new TableCell({ width: { size: 34, type: WidthType.PERCENTAGE }, margins: { right: 300 }, children: [
                p('', { after: 520 }), new Paragraph({ border: { top: { style: BorderStyle.SINGLE, size: 6, color: '6B7280', space: 4 } }, children: [t(role, { bold: true, size: 19 })] }),
                p([t('Name:', { size: 18, color: '4B5563' })], { after: 40 }), p([t('Date:', { size: 18, color: '4B5563' })])] })).concat([new TableCell({ width: { size: 32, type: WidthType.PERCENTAGE }, children: [
                new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: { top: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, bottom: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, left: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, right: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, insideHorizontal: NB, insideVertical: NB },
                    rows: [new TableRow({ height: { value: 1300, rule: 'atLeast' }, children: [new TableCell({ verticalAlign: VerticalAlign.CENTER, children: [p([t('Organisation seal', { size: 17, color: '9CA3AF' })], { align: AlignmentType.CENTER })] })] })] })] })]) })] }));

        // annexure
        body.push(new Paragraph({ children: [new PageBreak()] }), p([t('ANNEXURE A', { bold: true, size: 22, color: NAVY, spacing: 30 })], { after: 20 }),
            p([t(`Students needing remedial support and students within ${M.border_band} points of the pass mark`, { size: 19, color: '374151' })], { after: 140 }),
            c.annexRows.length > 1 ? table(c.annexRows, { center: [3], widths: [14, 26, 14, 11, 20, 15], size: 17, zebra: true }) : p('No student is below or close to the pass mark.'),
            note('This annexure contains personal information about students. Share it only with staff and authorities who need it.'));

        const footer = new Footer({ children: [new Paragraph({ border: { top: { style: BorderStyle.SINGLE, size: 4, color: LINE, space: 4 } }, tabStops: [{ type: TabStopType.RIGHT, position: 10200 }],
            children: [t(`${title} · ${M.exam} ${M.year} · Ref. ${M.ref}`, { size: 15, color: '6B7280' }), new TextRun({ font: FONT, size: 15, color: '6B7280', children: ['\tPage ', PageNumber.CURRENT, ' of ', PageNumber.TOTAL_PAGES] })] })] });
        const doc = new Document({ creator: 'RSSI portal', title: `${title} – ${subtitle}`, description: M.ref,
            numbering: { config: [{ reference: 'bul', levels: [{ level: 0, format: LevelFormat.BULLET, text: '•', alignment: AlignmentType.LEFT, style: { paragraph: { indent: { left: 360, hanging: 240 } } } }] }] },
            styles: { default: { document: { run: { font: FONT, size: 20 } } } },
            sections: [{ properties: { page: { size: { width: 11906, height: 16838 }, margin: { top: 850, bottom: 900, left: 900, right: 900, footer: 400 } } }, footers: { default: footer }, children: body }] });
        save(await Packer.toBlob(doc), fileName('docx'));
    }

    // ---------- PDF ----------
    async function makePdf() {
        await loadScript('https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js');
        await loadScript('https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.2/dist/jspdf.plugin.autotable.min.js');
        const c = content(), lg = await getLogo(), chart = chartImage();
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({ unit: 'mm', format: 'a4' });
        const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), Mg = 16, bottom = H - 18;
        const navy = [31, 59, 115], ink = [31, 41, 55], sub = [75, 85, 99];
        let y = 14, sec = 0;
        const need = hgt => { if (y + hgt > bottom) { doc.addPage(); y = 18; } };
        const text = (s, o = {}) => {
            doc.setFont('helvetica', o.bold ? 'bold' : (o.italic ? 'italic' : 'normal')); doc.setFontSize(o.size || 10); doc.setTextColor(...(o.color || ink));
            const indent = o.bullet ? 5 : 0, lines = doc.splitTextToSize(String(s), W - 2 * Mg - indent), lh = (o.size || 10) * 0.3528 * 1.25;
            need(lines.length * lh + 1);
            if (o.bullet) doc.text('•', Mg + 1, y);
            doc.text(lines, Mg + indent, y, { align: o.align || 'left', lineHeightFactor: 1.25 });
            y += (lines.length - 1) * lh + lh * 0.9 + (o.after ?? 1.5);
        };
        const h1 = s => { need(16); y += 4; doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5); doc.setTextColor(...navy); doc.text(`${++sec}.  ${s}`, Mg, y); doc.setDrawColor(207, 214, 226); doc.setLineWidth(0.3); doc.line(Mg, y + 1.8, W - Mg, y + 1.8); y += 7; };
        const h2 = s => { need(12); y += 2; text(s, { bold: true, size: 10.5, after: 1.5 }); };
        const T = { theme: 'grid', styles: { font: 'helvetica', fontSize: 8.8, cellPadding: 1.8, lineColor: [207, 214, 226], lineWidth: 0.2, textColor: ink, valign: 'middle' },
            headStyles: { fillColor: [238, 242, 249], textColor: navy, fontStyle: 'bold' }, alternateRowStyles: { fillColor: [250, 251, 253] }, margin: { left: Mg, right: Mg, bottom: 22, top: 18 } };
        const table = (rows, o = {}) => {
            const cs = {}; (o.center || []).forEach(i => cs[i] = { halign: 'center' }); (o.widths || []).forEach((w, i) => cs[i] = { ...(cs[i] || {}), cellWidth: (W - 2 * Mg) * w / 100 });
            if (rows.length <= 14) need(rows.length * 6.6 + 4);   // a short table moves to the next page whole
            doc.autoTable({ ...T, startY: y, head: [rows[0]], body: rows.slice(1), columnStyles: cs, styles: { ...T.styles, fontSize: o.size || 8.8 },
                didParseCell: d => { if (d.section === 'head' && (o.center || []).includes(d.column.index)) d.cell.styles.halign = 'center'; } });
            y = doc.lastAutoTable.finalY + 3;
        };

        // letterhead
        if (lg) { const hh = 19, ww = hh * lg.w / lg.h; doc.addImage(lg.url, 'PNG', Mg, y - 2, ww, hh); }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(15); doc.setTextColor(...navy); doc.text(ORG.name, W - Mg, y + 3, { align: 'right' });
        doc.setFontSize(8.8); doc.setTextColor(55, 65, 81); doc.text(ORG.sub, W - Mg, y + 7.5, { align: 'right' });
        doc.setFont('helvetica', 'normal'); doc.setFontSize(7.4); doc.setTextColor(...sub);
        doc.text(ORG.reg, W - Mg, y + 11.5, { align: 'right' }); doc.text(ORG.addr, W - Mg, y + 15, { align: 'right' }); doc.text(ORG.contact, W - Mg, y + 18.5, { align: 'right' });
        y += 22; doc.setDrawColor(...navy); doc.setLineWidth(0.7); doc.line(Mg, y, W - Mg, y); doc.setLineWidth(0.25); doc.line(Mg, y + 1.2, W - Mg, y + 1.2);
        y += 11;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(16); doc.setTextColor(...navy); doc.setCharSpace(0.6); doc.text(title.toUpperCase(), W / 2, y, { align: 'center' }); doc.setCharSpace(0);
        y += 6; doc.setFont('helvetica', 'normal'); doc.setFontSize(10.5); doc.setTextColor(55, 65, 81); doc.text(subtitle, W / 2, y, { align: 'center' }); y += 6;
        doc.autoTable({ ...T, startY: y, body: [['Reference no.', M.ref, 'Date of issue', M.generated], ['Centre', M.location, 'Compared with', M.prev ? `${M.prev} Examination ${M.year}` : 'First examination of the year'], ['Prepared by', M.by || '–', 'Pass mark', `Above ${Number(M.pass_mark).toFixed(2)}%`]],
            columnStyles: { 0: { fontStyle: 'bold', fillColor: [238, 242, 249], textColor: navy, cellWidth: 30 }, 2: { fontStyle: 'bold', fillColor: [238, 242, 249], textColor: navy, cellWidth: 30 } } });
        y = doc.lastAutoTable.finalY + 2;

        h1('Executive summary'); text(c.summary, { after: 3 }); table(c.keyRows, { center: [1, 2, 3], widths: [40, 20, 20, 20] });
        h1('Results by gender'); table(c.genderRows, { center: [1, 2, 3, 4], widths: [32, 17, 17, 17, 17] });
        h1('Grade distribution'); table(c.gradeRows, { center: [0, 2, 3, 4], widths: [12, 38, 18, 16, 16] });
        h1('Class-wise performance'); table(c.classRows, { center: [1, 2, 3, 4, 5], widths: [18, 11, 13, 13, 12, 12, 21] });
        if (chart) { const cw = (W - 2 * Mg) * 0.78, chh = cw * chart.h / chart.w; need(chh + 8); doc.addImage(chart.url, 'PNG', (W - cw) / 2, y, cw, chh); y += chh + 2; doc.setFont('helvetica', 'italic'); doc.setFontSize(8.5); doc.setTextColor(107, 114, 128); doc.text('Figure 1: Class average and pass rate' + (M.prev ? ` (compared with ${M.prev})` : ''), W / 2, y + 2, { align: 'center' }); y += 7; }
        h1('Subjects needing attention'); c.focus.length ? table(c.focusRows, { center: [2, 3, 4, 5], widths: [18, 26, 12, 14, 14, 16] }) : text('No subject has a class average below 60%.'); text('A subject is marked for attention when the class average is below 60%.', { italic: true, size: 8.5, color: [107, 114, 128] });
        h1('Top performers'); c.topRows.length > 1 ? table(c.topRows, { center: [1, 3], widths: [20, 12, 50, 18] }) : text('No student scored 75% or above.'); text('Ranks are given only to students scoring 75% or above.', { italic: true, size: 8.5, color: [107, 114, 128] });
        h1('Students needing support'); table(c.supportRows, { center: [1, 2], widths: [18, 16, 20, 46] }); text('Names are listed in Annexure A.', { italic: true, size: 8.5, color: [107, 114, 128] });

        h1('Strategy and action plan');
        h2(`Priorities for ${M.next}`); R.priorities.forEach(x => text(x, { bullet: true, size: 9.5 }));
        R.classes.forEach(cl => { h2(`${cl.class} – ${cl.status}`); text(`Target for ${M.next}: average ${cl.target_avg}% (now ${f2(cl.avg)}), pass rate ${cl.target_pass}% (now ${f1(cl.pass)}).`, { size: 9.5, bold: false }); cl.actions.forEach(a => text(a, { bullet: true, size: 9.5 })); });
        if (c.ai) {
            h2('Additional suggestions (prepared with AI assistance and reviewed by the centre)');
            if (c.ai.summary) text(c.ai.summary, { size: 9.5, after: 2 });
            (c.ai.school_priorities || []).forEach(x => text(x, { bullet: true, size: 9.5 }));
            (c.ai.classes || []).forEach(cl => { if (!(cl.actions || []).length) return; need(18); text(cl.class + (cl.goal ? '  –  ' + cl.goal : ''), { bold: true, size: 9.5, color: navy }); table([['Action', 'Responsibility', 'Timeline'], ...cl.actions.map(a => [a.action, a.who, a.when])], { widths: [60, 22, 18], size: 8.5 }); if (cl.check) text('Monitoring: ' + cl.check, { italic: true, size: 8.5, color: [107, 114, 128] }); });
            if (c.ai.parents) text('Working with parents: ' + c.ai.parents, { size: 9.5 });
            (c.ai.monitoring || []).forEach(x => text(x, { bullet: true, size: 9.5 }));
        }

        h1('Review and approval');
        table([['Class', "Class teacher's name", 'Signature', 'Date'], ...R.classes.map(cl => [cl.class, cl.teacher || '', '', ''])], { widths: [18, 34, 30, 18] });
        need(46); y += 18;
        const colW = (W - 2 * Mg) / 3;
        ['Centre In-charge', 'Director'].forEach((role, i) => { const x = Mg + i * colW; doc.setDrawColor(107, 114, 128); doc.setLineWidth(0.3); doc.line(x, y, x + colW - 12, y); doc.setFont('helvetica', 'bold'); doc.setFontSize(9.5); doc.setTextColor(...ink); doc.text(role, x, y + 5); doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(...sub); doc.text('Name:', x, y + 10); doc.text('Date:', x, y + 15); });
        doc.setLineDashPattern([1.2, 1.2], 0); doc.setDrawColor(156, 163, 175); doc.rect(Mg + 2 * colW, y - 18, colW, 30); doc.setLineDashPattern([], 0);
        doc.setFontSize(8.5); doc.setTextColor(156, 163, 175); doc.text('Organisation seal', Mg + 2.5 * colW, y - 2, { align: 'center' });
        y += 20;

        doc.addPage(); y = 20;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(...navy); doc.text('ANNEXURE A', Mg, y); y += 5;
        text(`Students needing remedial support and students within ${M.border_band} points of the pass mark`, { size: 9.5, color: [55, 65, 81], after: 3 });
        c.annexRows.length > 1 ? table(c.annexRows, { center: [3], widths: [14, 26, 14, 11, 20, 15], size: 8 }) : text('No student is below or close to the pass mark.');
        text('This annexure contains personal information about students. Share it only with staff and authorities who need it.', { italic: true, size: 8.5, color: [107, 114, 128] });

        // footer on every page
        const n = doc.internal.getNumberOfPages();
        for (let i = 1; i <= n; i++) {
            doc.setPage(i); doc.setDrawColor(207, 214, 226); doc.setLineWidth(0.25); doc.line(Mg, H - 13, W - Mg, H - 13);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor(107, 114, 128);
            doc.text(`${title} · ${M.exam} ${M.year} · Ref. ${M.ref}`, Mg, H - 9); doc.text(`Page ${i} of ${n}`, W - Mg, H - 9, { align: 'right' });
        }
        doc.setProperties({ title: `${title} – ${subtitle}`, subject: M.ref, creator: 'RSSI portal' });
        save(doc.output('blob'), fileName('pdf'));
    }

    // ================= One-page summary (the earlier review format) =================
    function summaryData() {
        const S = R.summary || {};
        const exam = `${M.exam} Examination ${M.year}`;
        const head = `Performance Review: ${exam}` + (M.location && !/^All /.test(M.location) ? ` (${M.location})` : '');
        const prevName = M.prev ? `${M.prev} Examination ${M.year}` : 'previous examination';
        const metrics = [   // [group, item, value]; the group is merged down over the rows that share it
            ['Total number of students appeared', '', String(K.appeared)],
            [`Comparison with ${prevName}`, 'Increase count', String(S.increase ?? 'N/A')],
            [`Comparison with ${prevName}`, 'Decrease count', String(S.decrease ?? 'N/A')],
            ['Gender ratio', 'Male students appeared', String(S.male ?? 0)],
            ['Gender ratio', 'Female students appeared', String(S.female ?? 0)],
        ];
        if (S.other) metrics.push(['Gender ratio', 'Other / not recorded', String(S.other)]);
        const pp = (p, n) => n ? `${p} (${(p / n * 100).toFixed(0)}%)` : String(p);
        metrics.push(['Overall pass – fail', `Pass ${pp(K.pass, K.appeared)}`, `Fail ${K.fail}`],
            ['Male pass – fail', `Pass ${pp(S.male_pass ?? 0, S.male ?? 0)}`, `Fail ${S.male_fail ?? 0}`],
            ['Female pass – fail', `Pass ${pp(S.female_pass ?? 0, S.female ?? 0)}`, `Fail ${S.female_fail ?? 0}`]);
        const divisions = [['Percentage', 'Division', 'Students'], ...(S.divisions || []).filter(d => d[1] !== 'Below pass mark' || d[2] > 0).map(d => [d[0], d[1], String(d[2])])];
        const distinction = [['Class', 'Students with distinction'], ...R.classes.map(c => [c.class, c.appeared ? `${Math.round(c.distinction_pct)}%  (${c.distinction} of ${c.appeared})` : '–'])];
        const topCell = t => !t ? '' : (t.rank_label && t.rank_label !== 'X' ? rankTxt(t.rank_label) + '  ' : '') + `${t.name}  ${t.percentage}`;
        const classes = [['Class', 'Class teacher', 'Students', 'Average', 'Improved', 'Subject focus areas', 'Top 3 (rank, name, score)', '', '', 'Class teacher\'s signature'],
            ...R.classes.map(c => [c.class, c.teacher || '', String(c.appeared), f2(c.avg), c.improved === null ? 'N/A' : f1(c.improved),
                c.weak && Object.keys(c.weak).length ? Object.keys(c.weak).join(', ') : 'None below 60%', topCell(c.top[0]), topCell(c.top[1]), topCell(c.top[2]), ''])];
        return { head, metrics, divisions, distinction, classes };
    }

    async function makeSummaryPdf() {
        await loadScript('https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js');
        await loadScript('https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.2/dist/jspdf.plugin.autotable.min.js');
        const d = summaryData(), lg = await getLogo();
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({ unit: 'mm', format: 'a4', orientation: 'landscape' });
        const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), Mg = 10;
        const navy = [31, 59, 115], ink = [31, 41, 55], sub = [75, 85, 99];
        const many = R.classes.length > 9, fs = many ? 7 : 7.8;
        const T = { theme: 'grid', styles: { font: 'helvetica', fontSize: fs, cellPadding: 1.25, lineColor: [150, 160, 175], lineWidth: 0.2, textColor: ink, valign: 'middle' },
            headStyles: { fillColor: [238, 242, 249], textColor: navy, fontStyle: 'bold', halign: 'center' }, margin: { left: Mg, right: Mg, bottom: 12 } };
        // letterhead, compact
        let y = 8;
        if (lg) { const hh = 13, ww = hh * lg.w / lg.h; doc.addImage(lg.url, 'PNG', Mg, y, ww, hh); }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5); doc.setTextColor(...navy); doc.text(ORG.name, W - Mg, y + 3.5, { align: 'right' });
        doc.setFontSize(8); doc.setTextColor(55, 65, 81); doc.text(ORG.sub, W - Mg, y + 7.3, { align: 'right' });
        doc.setFont('helvetica', 'normal'); doc.setFontSize(6.8); doc.setTextColor(...sub);
        doc.text(ORG.reg + '  ·  ' + ORG.addr, W - Mg, y + 10.6, { align: 'right' }); doc.text(ORG.contact, W - Mg, y + 13.6, { align: 'right' });
        y += 16; doc.setDrawColor(...navy); doc.setLineWidth(0.6); doc.line(Mg, y, W - Mg, y); doc.setLineWidth(0.2); doc.line(Mg, y + 0.9, W - Mg, y + 0.9);
        y += 6.5; doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(...navy); doc.text(d.head, W / 2, y, { align: 'center' });
        doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor(...sub); doc.text(`Ref. ${M.ref}  ·  Issued ${M.generated}  ·  Pass mark above ${Number(M.pass_mark).toFixed(2)}%`, W / 2, y + 4, { align: 'center' });
        y += 7;
        // three tables side by side
        const w1 = 118, w2 = 78, w3 = W - 2 * Mg - w1 - w2 - 10, x2 = Mg + w1 + 5, x3 = x2 + w2 + 5;
        const body1 = [];
        d.metrics.forEach((m, i) => {
            const first = i === 0 || d.metrics[i - 1][0] !== m[0], span = d.metrics.filter(x => x[0] === m[0]).length;
            const row = [];
            if (first) row.push({ content: m[0], rowSpan: span, styles: { fontStyle: 'bold', fillColor: [250, 251, 253] } });
            if (m[1] === '') row.push({ content: m[2], colSpan: 2, styles: { halign: 'center', fontStyle: 'bold' } }); else row.push(m[1], { content: m[2], styles: { halign: 'center' } });
            body1.push(row);
        });
        doc.autoTable({ ...T, startY: y, head: [['Metric', { content: 'Count', colSpan: 2 }]], body: body1, tableWidth: w1, margin: { left: Mg },
            columnStyles: { 0: { cellWidth: 52 }, 1: { cellWidth: 40 } } });
        const yA = doc.lastAutoTable.finalY;
        doc.autoTable({ ...T, startY: y, head: [d.divisions[0]], body: d.divisions.slice(1), tableWidth: w2, margin: { left: x2 }, columnStyles: { 0: { halign: 'center' }, 2: { halign: 'center' } } });
        const yB = doc.lastAutoTable.finalY;
        doc.autoTable({ ...T, startY: y, head: [[{ content: 'Class-wise distinction (75% and above)', colSpan: 2 }], d.distinction[0]], body: d.distinction.slice(1), tableWidth: w3, margin: { left: x3 }, columnStyles: { 1: { halign: 'center' } } });
        y = Math.max(yA, yB, doc.lastAutoTable.finalY) + 4;
        // class results with top 3, class teacher and signature
        const head = [[{ content: 'Class', rowSpan: 2 }, { content: 'Class teacher', rowSpan: 2 }, { content: 'Students', rowSpan: 2 }, { content: 'Average', rowSpan: 2 }, { content: 'Improved' + (M.prev ? ` (vs ${M.prev})` : ''), rowSpan: 2 },
                       { content: 'Subject focus areas', rowSpan: 2 }, { content: 'Top 3', colSpan: 3 }, { content: 'Class teacher\'s signature', rowSpan: 2 }], ['1', '2', '3']];
        doc.autoTable({ ...T, startY: y, head, body: d.classes.slice(1), styles: { ...T.styles, minCellHeight: many ? 6 : 7.5 },
            columnStyles: { 0: { cellWidth: 17, fontStyle: 'bold' }, 1: { cellWidth: 30 }, 2: { cellWidth: 14, halign: 'center' }, 3: { cellWidth: 16, halign: 'center' }, 4: { cellWidth: 18, halign: 'center' }, 5: { cellWidth: 34 }, 9: { cellWidth: 30 } } });
        y = doc.lastAutoTable.finalY + 4;
        // sign-off
        if (y + 22 > H - 10) { doc.addPage(); y = 16; }
        const colW = (W - 2 * Mg) / 3;
        doc.setFontSize(8.5);
        ['Centre In-charge', 'Director'].forEach((role, i) => {
            const x = Mg + i * colW;
            [['Name', 0], ['Signature', 6.5], ['Date', 13]].forEach(([l, dy]) => {
                doc.setFont('helvetica', 'bold'); doc.setTextColor(...ink); doc.text(`${role}'s ${l.toLowerCase()}:`, x, y + 3 + dy);
                doc.setDrawColor(150); doc.setLineWidth(0.2); doc.line(x + 38, y + 3.4 + dy, x + colW - 10, y + 3.4 + dy);
            });
        });
        doc.setLineDashPattern([1, 1], 0); doc.setDrawColor(156, 163, 175); doc.rect(Mg + 2 * colW + 10, y - 1, colW - 10, 19); doc.setLineDashPattern([], 0);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor(156, 163, 175); doc.text('Organisation seal', Mg + 2 * colW + 10 + (colW - 10) / 2, y + 9.5, { align: 'center' });
        const n = doc.internal.getNumberOfPages();
        for (let i = 1; i <= n; i++) { doc.setPage(i); doc.setFont('helvetica', 'normal'); doc.setFontSize(6.8); doc.setTextColor(107, 114, 128); doc.text(`Performance Review (summary) · ${M.exam} ${M.year} · Ref. ${M.ref}`, Mg, H - 5); doc.text(`Page ${i} of ${n}`, W - Mg, H - 5, { align: 'right' }); }
        doc.setProperties({ title: d.head, subject: M.ref, creator: 'RSSI portal' });
        save(doc.output('blob'), fileName('pdf').replace('Performance_Review_', 'Performance_Summary_'));
    }

    async function makeSummaryDocx() {
        await loadScript('https://cdn.jsdelivr.net/npm/docx@8.5.0/build/index.umd.js');
        const D = window.docx;
        const { Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, AlignmentType, BorderStyle, ImageRun, ShadingType, Footer, PageNumber, VerticalAlign, TabStopType, PageOrientation } = D;
        const d = summaryData(), lg = await getLogo();
        const FONT = 'Calibri', many = R.classes.length > 9, FS = many ? 15 : 16;
        const t = (s, o = {}) => new TextRun({ text: String(s ?? ''), font: FONT, size: o.size || FS, bold: !!o.bold, color: o.color, italics: !!o.italics });
        const B = { style: BorderStyle.SINGLE, size: 4, color: '8C96A8' }, NB = { style: BorderStyle.NONE, size: 0, color: 'FFFFFF' };
        const grid = { top: B, bottom: B, left: B, right: B, insideHorizontal: B, insideVertical: B };
        const none = { top: NB, bottom: NB, left: NB, right: NB, insideHorizontal: NB, insideVertical: NB };
        const cell = (s, o = {}) => new TableCell({ children: [new Paragraph({ alignment: o.center ? AlignmentType.CENTER : AlignmentType.LEFT, children: [t(s, { bold: o.bold, color: o.color })] })],
            shading: o.fill ? { type: ShadingType.CLEAR, color: 'auto', fill: o.fill } : undefined, verticalAlign: VerticalAlign.CENTER, columnSpan: o.span, rowSpan: o.rows,
            margins: { top: 35, bottom: 35, left: 80, right: 80 }, width: o.w ? { size: o.w, type: WidthType.PERCENTAGE } : undefined });
        const hc = (s, o = {}) => cell(s, { ...o, bold: true, fill: FILL, color: NAVY, center: true });
        // fixed column widths (twips) so Word and LibreOffice lay the columns out the same way
        const tbl = (rows, cols) => new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: grid, rows, columnWidths: cols, layout: cols ? D.TableLayoutType.FIXED : undefined });
        const PAGE_W = 16838 - 1120;
        // letterhead
        const logoBuf = lg ? await lg.blob.arrayBuffer() : null;
        const lh = new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: { ...none, bottom: { style: BorderStyle.DOUBLE, size: 6, color: NAVY } }, rows: [new TableRow({ children: [
            new TableCell({ width: { size: 14, type: WidthType.PERCENTAGE }, verticalAlign: VerticalAlign.CENTER, margins: { bottom: 80 }, children: [new Paragraph({ children: logoBuf ? [new ImageRun({ data: logoBuf, transformation: { width: Math.round(46 * lg.w / lg.h), height: 46 } })] : [t('RSSI', { bold: true, size: 30, color: NAVY })] })] }),
            new TableCell({ width: { size: 86, type: WidthType.PERCENTAGE }, verticalAlign: VerticalAlign.CENTER, margins: { bottom: 80 }, children: [
                new Paragraph({ alignment: AlignmentType.RIGHT, children: [t(ORG.name, { bold: true, size: 25, color: NAVY })] }),
                new Paragraph({ alignment: AlignmentType.RIGHT, children: [t(ORG.sub, { bold: true, size: 16, color: '374151' })] }),
                new Paragraph({ alignment: AlignmentType.RIGHT, children: [t(ORG.reg, { size: 13, color: '4B5563' })] }),
                new Paragraph({ alignment: AlignmentType.RIGHT, children: [t(ORG.addr, { size: 13, color: '4B5563' })] }),
                new Paragraph({ alignment: AlignmentType.RIGHT, children: [t(ORG.contact, { size: 13, color: '4B5563' })] })] })] })] });
        const title = [new Paragraph({ alignment: AlignmentType.CENTER, spacing: { before: 120, after: 0 }, children: [t(d.head, { bold: true, size: 24, color: NAVY })] }),
            new Paragraph({ alignment: AlignmentType.CENTER, spacing: { after: 100 }, children: [t(`Ref. ${M.ref}  ·  Issued ${M.generated}  ·  Pass mark above ${Number(M.pass_mark).toFixed(2)}%`, { size: 14, color: '4B5563' })] })];
        // metrics with merged group cells
        const mRows = [new TableRow({ tableHeader: true, children: [hc('Metric', { w: 46 }), hc('Count', { span: 2 })] })];
        d.metrics.forEach((m, i) => {
            const first = i === 0 || d.metrics[i - 1][0] !== m[0], span = d.metrics.filter(x => x[0] === m[0]).length, ch = [];
            if (first) ch.push(cell(m[0], { bold: true, rows: span > 1 ? span : undefined, fill: 'FAFBFD', w: 46 }));
            if (m[1] === '') ch.push(cell(m[2], { span: 2, center: true, bold: true })); else ch.push(cell(m[1], { w: 32 }), cell(m[2], { center: true, w: 22 }));
            mRows.push(new TableRow({ children: ch }));
        });
        const divT = tbl([new TableRow({ children: d.divisions[0].map(h => hc(h)) }), ...d.divisions.slice(1).map(r => new TableRow({ children: [cell(r[0], { center: true }), cell(r[1]), cell(r[2], { center: true })] }))]);
        const disT = tbl([new TableRow({ children: [hc('Class-wise distinction (75% and above)', { span: 2 })] }), new TableRow({ children: d.distinction[0].map(h => hc(h)) }),
            ...d.distinction.slice(1).map(r => new TableRow({ children: [cell(r[0]), cell(r[1], { center: true })] }))]);
        const top = new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: none, rows: [new TableRow({ children: [
            new TableCell({ width: { size: 42, type: WidthType.PERCENTAGE }, margins: { right: 120 }, children: [tbl(mRows, [2700, 2400, 1350])] }),
            new TableCell({ width: { size: 29, type: WidthType.PERCENTAGE }, margins: { right: 120 }, children: [divT] }),
            new TableCell({ width: { size: 29, type: WidthType.PERCENTAGE }, children: [disT] })] })] });
        // classes
        const W = [7, 12, 6, 7, 8, 13, 12, 12, 12, 11];   // % of the page width
        const cRows = [new TableRow({ tableHeader: true, children: ['Class', 'Class teacher', 'Students', 'Average', 'Improved' + (M.prev ? ` (vs ${M.prev})` : ''), 'Subject focus areas'].map((h, i) => hc(h, { rows: 2, w: W[i] }))
                .concat([hc('Top 3 (rank, name, score)', { span: 3 }), hc("Class teacher's signature", { rows: 2, w: W[9] })]) }),
            new TableRow({ tableHeader: true, children: ['1', '2', '3'].map((h, i) => hc(h, { w: W[6 + i] })) }),
            ...d.classes.slice(1).map(r => new TableRow({ cantSplit: true, height: { value: many ? 330 : 420, rule: 'atLeast' }, children: r.map((v, i) => cell(v, { bold: i === 0, center: [2, 3, 4].includes(i), w: W[i] })) }))];
        const cCols = W.map(w => Math.round(PAGE_W * w / 100));
        // sign-off
        const signCol = role => new TableCell({ width: { size: 34, type: WidthType.PERCENTAGE }, children: ['Name', 'Signature', 'Date'].map(l => new Paragraph({ spacing: { before: 90 }, tabStops: [{ type: TabStopType.LEFT, position: 4300, leader: 'underscore' }], children: [t(`${role}'s ${l.toLowerCase()}:`, { bold: true, size: 17 }), t('\t', { size: 17 })] })) });
        const seal = new TableCell({ width: { size: 32, type: WidthType.PERCENTAGE }, children: [new Table({ width: { size: 100, type: WidthType.PERCENTAGE },
            borders: { top: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, bottom: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, left: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, right: { style: BorderStyle.DASHED, size: 6, color: '9CA3AF' }, insideHorizontal: NB, insideVertical: NB },
            rows: [new TableRow({ height: { value: 900, rule: 'atLeast' }, children: [new TableCell({ verticalAlign: VerticalAlign.CENTER, children: [new Paragraph({ alignment: AlignmentType.CENTER, children: [t('Organisation seal', { size: 15, color: '9CA3AF' })] })] })] })] })] });
        const sign = new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: none, rows: [new TableRow({ cantSplit: true, children: [signCol('Centre In-charge'), signCol('Director'), seal] })] });
        const footer = new Footer({ children: [new Paragraph({ tabStops: [{ type: TabStopType.RIGHT, position: 15600 }], children: [t(`Performance Review (summary) · ${M.exam} ${M.year} · Ref. ${M.ref}`, { size: 13, color: '6B7280' }), new TextRun({ font: FONT, size: 13, color: '6B7280', children: ['\tPage ', PageNumber.CURRENT, ' of ', PageNumber.TOTAL_PAGES] })] })] });
        const doc = new Document({ creator: 'RSSI portal', title: d.head, description: M.ref, styles: { default: { document: { run: { font: FONT, size: FS } } } },
            sections: [{ properties: { page: { size: { orientation: PageOrientation.LANDSCAPE, width: 11906, height: 16838 }, margin: { top: 500, bottom: 500, left: 560, right: 560, footer: 260 } } }, footers: { default: footer },
                children: [lh, ...title, top, new Paragraph({ spacing: { after: 100 }, children: [] }), tbl(cRows, cCols), new Paragraph({ spacing: { after: 120 }, children: [] }), sign] }] });
        save(await Packer.toBlob(doc), fileName('docx').replace('Performance_Review_', 'Performance_Summary_'));
    }

    document.querySelectorAll('[data-dl]').forEach(b => b.addEventListener('click', async () => {
        const btn = document.getElementById('prDlBtn'), old = btn.innerHTML;
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Preparing…';
        try { await ({ pdf: makePdf, docx: makeDocx, spdf: makeSummaryPdf, sdocx: makeSummaryDocx }[b.dataset.dl])(); }
        catch (e) { console.error(e); alert('Could not make the file. Please check your internet connection and try again.'); }
        btn.disabled = false; btn.innerHTML = old;
    }));
    window.prMakeDocx = makeDocx; window.prMakePdf = makePdf; window.prMakeSummaryDocx = makeSummaryDocx; window.prMakeSummaryPdf = makeSummaryPdf;   // for testing
})();
