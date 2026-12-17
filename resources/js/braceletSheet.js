// Printable access bracelets: A4 landscape sheets with 7 cut-out strips of 278 x 26 mm (any color printer,
// thick paper or synthetic paper), plus a CSV for a print shop. The QR is drawn here (see qrSvg.js):
// bracelet codes open the door, so they are never sent to an outside QR service.

import { qrSvgMarkup } from './qrSvg';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export const BRACELETS_PER_SHEET = 7;

export const BRACELET_THEMES = [
    { id: 'event', name: 'Color de la invitación', background: null, text: '#ffffff', soft: '#ffffffcc' },
    { id: 'wine', name: 'Bordó', background: '#4A2230', text: '#ffffff', soft: '#fde7d6' },
    { id: 'black', name: 'Negro', background: '#111827', text: '#ffffff', soft: '#d1d5db' },
    { id: 'gold', name: 'Dorado', background: '#92400e', text: '#ffffff', soft: '#fde68a' },
    { id: 'emerald', name: 'Verde', background: '#065f46', text: '#ffffff', soft: '#a7f3d0' },
    { id: 'navy', name: 'Azul noche', background: '#1e3a8a', text: '#ffffff', soft: '#bfdbfe' },
    { id: 'white', name: 'Blanco (ahorra tinta)', background: '#ffffff', text: '#18181b', soft: '#52525b', light: true },
];

const DEFAULT_COLOR = '#4A2230';

export const resolveTheme = (themeId, eventColor) => {
    const theme = BRACELET_THEMES.find(t => t.id === themeId) || BRACELET_THEMES[0];
    return theme.background ? theme : { ...theme, background: eventColor || DEFAULT_COLOR };
};

const formatDate = (d) => {
    if (!d) return '';
    const date = new Date(`${String(d).slice(0, 10)}T12:00:00`);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('es-PY', { day: 'numeric', month: 'long', year: 'numeric' });
};

const strip = (item, doc, theme, options) => {
    const personalized = item.kind === 'personalized' && item.person_name;
    const title = options.title || doc.event.title || 'Evento';
    const details = [formatDate(doc.event.event_date), options.label].filter(Boolean).join(' · ');

    const main = personalized
        ? `<div class="name">${esc(item.person_name)}</div>
           ${options.showTable && item.table_number ? `<div class="table">${esc(item.table_number)}</div>` : ''}`
        : `<div class="access">Acceso</div>`;

    return `<div class="strip">
        <div class="tab"><span>Pegar aquí</span></div>
        <div class="info">
            <div class="title">${esc(title)}</div>
            ${details ? `<div class="details">${esc(details)}</div>` : ''}
            ${main}
        </div>
        <div class="qr">${qrSvgMarkup(item.code)}</div>
        <div class="meta">
            <div class="number">#${String(item.number).padStart(3, '0')}</div>
            <div class="code">••••${esc(item.last4)}</div>
            <div class="batch">${esc(item.batch || doc.batch || '')}</div>
        </div>
        <div class="tail">${esc(options.footer || 'Pulsera personal e intransferible')}</div>
    </div>`;
};

/**
 * Full HTML page with every bracelet of the document returned by the API (`document` of
 * POST /api/events/{id}/bracelets/batch|personalized|print), ready for printHtml().
 */
export const buildBraceletSheet = (doc, { themeId = 'event', title = '', label = '', footer = '', showTable = true } = {}) => {
    const theme = resolveTheme(themeId, doc.event.primary_color);
    const options = { title, label, footer, showTable };
    const sheets = [];
    for (let i = 0; i < doc.items.length; i += BRACELETS_PER_SHEET) {
        sheets.push(doc.items.slice(i, i + BRACELETS_PER_SHEET));
    }

    const css = `
        *{box-sizing:border-box}
        @page{size:A4 landscape;margin:7mm}
        body{margin:0;font-family:'Helvetica Neue',Arial,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}
        .sheet{display:flex;flex-direction:column;gap:1.5mm}
        .sheet + .sheet{break-before:page}
        .strip{width:278mm;height:26mm;display:flex;align-items:stretch;border:0.3mm dashed ${theme.light ? '#a1a1aa' : theme.background};
            background:${theme.background};color:${theme.text};overflow:hidden;break-inside:avoid}
        .tab{width:26mm;flex-shrink:0;display:flex;align-items:center;justify-content:center;border-right:0.3mm dashed ${theme.light ? '#a1a1aa' : theme.soft};
            background:${theme.light ? '#f4f4f5' : 'rgba(0,0,0,.18)'}}
        .tab span{font-size:6.5pt;letter-spacing:.12em;text-transform:uppercase;color:${theme.soft};writing-mode:vertical-rl;transform:rotate(180deg)}
        .info{width:86mm;flex-shrink:0;padding:2.5mm 4mm;display:flex;flex-direction:column;justify-content:center;gap:.6mm;min-width:0}
        .title{font-family:Georgia,'Times New Roman',serif;font-size:12pt;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .details{font-size:7pt;color:${theme.soft};letter-spacing:.04em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .name{font-size:11pt;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .table{font-size:8pt;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:${theme.soft}}
        .access{font-size:9pt;font-weight:800;text-transform:uppercase;letter-spacing:.3em;color:${theme.soft}}
        .qr{width:24mm;height:24mm;margin:1mm 0;flex-shrink:0;background:#fff;border-radius:1mm;padding:.6mm}
        .qr svg{width:100%;height:100%;display:block}
        .meta{width:44mm;flex-shrink:0;padding:2mm 3.5mm;display:flex;flex-direction:column;justify-content:center;gap:.5mm}
        .number{font-size:11pt;font-weight:800}
        .code{font-family:'Courier New',monospace;font-size:8pt;color:${theme.soft}}
        .batch{font-size:6pt;color:${theme.soft};white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .tail{flex:1;min-width:0;display:flex;align-items:center;justify-content:center;padding:0 3mm;border-left:0.3mm dashed ${theme.light ? '#d4d4d8' : theme.soft};
            font-size:6.5pt;letter-spacing:.1em;text-transform:uppercase;color:${theme.soft};text-align:center}
    `;

    const body = sheets.map(items => `<div class="sheet">${items.map(item => strip(item, doc, theme, options)).join('')}</div>`).join('');

    return `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Pulseras · ${esc(doc.batch)}</title><style>${css}</style></head><body>${body}</body></html>`;
};

/**
 * CSV of a batch for a print shop that makes the bracelets (Tyvek / vinyl). It holds the full codes:
 * whoever has it can copy the bracelets, so share it only with the print shop.
 */
export const downloadBraceletsCsv = (doc) => {
    const rows = [
        ['numero', 'lote', 'tipo', 'nombre', 'mesa', 'terminacion', 'codigo_qr'],
        ...doc.items.map(item => [
            item.number,
            item.batch || doc.batch,
            item.kind === 'personalized' ? 'nominal' : 'en_blanco',
            item.person_name || '',
            item.table_number || '',
            item.last4,
            item.code,
        ]),
    ];
    const csv = rows.map(row => row.map(cell => `"${String(cell ?? '').replace(/"/g, '""')}"`).join(',')).join('\n');
    const url = URL.createObjectURL(new Blob([`\uFEFF${csv}`], { type: 'text/csv;charset=utf-8;' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `pulseras-${String(doc.batch || 'lote').toLowerCase().replace(/[^a-z0-9-]+/g, '-')}.csv`;
    link.click();
    URL.revokeObjectURL(url);
};
