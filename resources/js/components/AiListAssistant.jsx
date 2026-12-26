import React, { useMemo, useRef, useState } from 'react';
import * as XLSX from 'xlsx';
import { Upload, Download, Users, AlertCircle, CheckCircle2, X, FileSpreadsheet, ChevronDown, ChevronUp, RotateCcw, MessageSquare, Copy, Check, ExternalLink, Smartphone, Send } from 'lucide-react';
import { apiFetch } from '../api';
import { externalFirstMessage, missingData, usesExternalInvitation } from '../externalInvitation';
import { normalizePhone, cleanGuestName } from './ExcelUploadModal';
import SpreadsheetGrid from './SpreadsheetGrid';
import { SHEET_COLUMNS as COLUMNS, splitList, toInt, validateSheet, sheetRowToImport, isFilledRow, sheetPeople, downloadSheet, buildReviewWorkbookData, buildReviewWhatsAppMessage, emptySheetRow, sheetRowsFromFile, autoFixSheet, companionCellHint, fillGenericCompanions, filterConditionalTags, adaptSinglePluralPhrases } from '../guestSheet';

export default function AiListAssistant({ event, showToast, onImported }) {
    const [file, setFile] = useState(null);
    const [grid, setGrid] = useState(() => Array.from({ length: 12 }, emptySheetRow));
    const [importing, setImporting] = useState(false);
    const [error, setError] = useState(null);
    const [fixReport, setFixReport] = useState(null);
    const [showAllSuggestions, setShowAllSuggestions] = useState(false);
    const [previewGuestRow, setPreviewGuestRow] = useState(null);
    const [copiedMessage, setCopiedMessage] = useState(false);
    const [reviewModalOpen, setReviewModalOpen] = useState(false);
    const [reviewMessage, setReviewMessage] = useState('');
    const [copiedReviewMsg, setCopiedReviewMsg] = useState(false);
    const gridInputRef = useRef(null);

    // Problems of each row, checked live while editing
    const rowErrors = useMemo(() => (grid ? validateSheet(grid) : {}), [grid]);
    // What the automatic corrections would do right now (suggested on top of the spreadsheet)
    const suggestion = useMemo(() => (grid ? autoFixSheet(grid) : null), [grid]);
    // Review workbook summary & observations for sending the corrected Excel to confirm
    const reviewData = useMemo(() => buildReviewWorkbookData({
        rows: grid,
        eventName: event?.couple_names || event?.title || '',
        rowErrors,
        fixReport,
        suggestion,
    }), [grid, event, rowErrors, fixReport, suggestion]);

    const applyAutoFix = () => {
        const result = autoFixSheet(grid);
        setGrid(result.rows);
        setFixReport({ changes: result.changes, pending: result.pending });
        setShowAllSuggestions(false);
    };

    const applyFillGenericCompanions = () => {
        const result = fillGenericCompanions(grid);
        if (result.filledCount > 0) {
            setGrid(result.rows);
            showToast && showToast(`Se completaron ${result.filledCount} acompañantes genéricos.`);
        } else {
            showToast && showToast('Todas las invitaciones con cupo ya tienen acompañantes.');
        }
    };

    if (!event) {
        return <div className="p-12 text-center text-xs text-zinc-500">Seleccioná un evento para usar la planilla de invitados.</div>;
    }

    const isEventActive = event ? (event.is_active !== false) : true;
    const filledRows = (grid || []).filter(isFilledRow);
    const people = sheetPeople(grid);
    const errorCount = Object.keys(rowErrors).length;
    const canImport = isEventActive && filledRows.length > 0 && errorCount === 0;

    // Read an uploaded Excel directly into the spreadsheet
    const readFile = (uploaded) => {
        setError(null);
        setFile(uploaded);
        setFixReport(null);
        setShowAllSuggestions(false);
        const reader = new FileReader();
        reader.onload = (e) => {
            try {
                const buffer = e.target.result;
                let wb;
                if (/\.(csv|txt)$/i.test(uploaded.name)) {
                    let text;
                    try { text = new TextDecoder('utf-8', { fatal: true }).decode(buffer); } catch { text = new TextDecoder('windows-1252').decode(buffer); }
                    wb = XLSX.read(text.replace(/^﻿/, ''), { type: 'string' });
                } else {
                    wb = XLSX.read(new Uint8Array(buffer), { type: 'array' });
                }
                const ws = wb.Sheets[wb.SheetNames[0]];
                const all = XLSX.utils.sheet_to_json(ws, { header: 1, defval: '', blankrows: true, raw: false });
                const start = ws['!ref'] ? XLSX.utils.decode_range(ws['!ref']).s.r : 0;
                const score = (r) => (r || []).filter((c) => /nombre|invitad|tel[eé]f|celular|whatsapp|mesa|acompa|cantidad|total|personas/i.test(String(c))).length;
                let headerIdx = 0;
                all.slice(0, 10).forEach((r, i) => { if (score(r) > score(all[headerIdx])) headerIdx = i; });
                const headers = (all[headerIdx] || []).map((h) => String(h || '').trim());
                const rows = all.slice(headerIdx + 1)
                    .map((cells, i) => ({ row: start + headerIdx + i + 2, cells: cells.map((c) => String(c ?? '').trim()) }))
                    .filter((r) => r.cells.some((c) => c !== ''));
                if (!rows.length) {
                    setError('El archivo no tiene filas con datos.');
                    return;
                }
                const fromFile = sheetRowsFromFile(headers, rows);
                const kept = (grid || []).filter(isFilledRow);
                // Something already typed: replace it, or add the file's rows after it
                const replace = !kept.length || window.confirm(`¿Reemplazar las ${kept.length} filas de la planilla por las del Excel?\n\nAceptar = reemplazar · Cancelar = agregar las filas del Excel al final`);
                setGrid(replace ? fromFile : [...kept, ...fromFile]);
            } catch (err) {
                console.error(err);
                setError('No se pudo leer el archivo. Subí un .xlsx, .xls o .csv.');
            }
        };
        reader.readAsArrayBuffer(uploaded);
    };

    const importList = async () => {
        if (!canImport || importing) return;
        if (!window.confirm(`¿Importar ${filledRows.length} invitaciones (${people} personas) a ${event.couple_names || event.title}?`)) return;
        setImporting(true);
        const { ok, json } = await apiFetch(`/api/events/${event.id}/guests/import`, {
            method: 'POST',
            body: JSON.stringify({
                guests: filledRows.map((row) => sheetRowToImport(row, cleanGuestName)),
            }),
        });
        setImporting(false);
        showToast && showToast(json?.message || (ok ? 'Lista importada.' : 'No se pudo importar la lista.'));
        if (ok) onImported && onImported();
    };

    const download = () => {
        const eventBase = (event?.couple_names || event?.title || file?.name || 'Lista de invitados')
            .replace(/\.[^.]+$/, '')
            .replace(/[\\/:*?"<>|]/g, '')
            .trim();
        downloadSheet(
            grid,
            `${eventBase || 'Lista de invitados'} - para confirmar.xlsx`,
            normalizePhone,
            reviewData.extraSheets
        );
        showToast && showToast('Excel descargado con las hojas "Invitados", "Resumen y Revisión" y observaciones.');
    };

    const openReviewModal = () => {
        const msg = buildReviewWhatsAppMessage({
            eventName: event?.couple_names || event?.title || '',
            stats: reviewData.stats,
            appliedChangesCount: fixReport?.changes?.length || 0,
            pendingCount: (fixReport?.pending?.length || 0) + (suggestion?.changes?.length || 0),
        });
        setReviewMessage(msg);
        setCopiedReviewMsg(false);
        setReviewModalOpen(true);
    };

    const reset = () => {
        if (filledRows.length > 0 && !window.confirm('¿Limpiar la planilla para empezar de nuevo? Se perderán las filas que no hayas importado.')) {
            return;
        }
        setFile(null);
        setGrid(Array.from({ length: 12 }, emptySheetRow));
        setError(null);
        setFixReport(null);
        setShowAllSuggestions(false);
        setPreviewGuestRow(null);
        setReviewModalOpen(false);
    };

    const formatWhatsAppInvitation = (row) => {
        const total = Math.max(1, toInt(row.total, 1));
        const isSingle = total === 1;
        let rawTemplate = isSingle && event?.message_template_single
            ? event.message_template_single
            : (event?.message_template || "¡Hola {nombre}! Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\nRespondé directamente a este mensaje:\n1️⃣ 1 - Confirmar Asistencia\n2️⃣ 2 - No podré asistir");

        rawTemplate = filterConditionalTags(rawTemplate, total);
        if (isSingle && !event?.message_template_single) {
            rawTemplate = adaptSinglePluralPhrases(rawTemplate, 1);
        }

        const guestName = cleanGuestName(row.name) || 'Invitado';
        const coupleName = event?.couple_names || event?.title || 'nosotros';

        const loc = event?.location;
        let formattedLocation = 'Por confirmar';
        if (loc && loc !== 'Por confirmar') {
            if (loc.startsWith('http://') || loc.startsWith('https://')) {
                formattedLocation = loc;
            } else {
                formattedLocation = `${loc}\n🗺️ Ver en Google Maps: https://maps.google.com/?q=${encodeURIComponent(loc)}`;
            }
        }

        const placesText = total === 1 ? '1 persona' : `${total} personas`;

        let text = rawTemplate;
        if (total > 1 && !text.includes('{lugares}')) {
            const line = '🎟️ Lugares reservados: *{lugares}*';
            text = /^.*respond/im.test(text) ? text.replace(/^(.*respond)/im, `${line}\n\n$1`) : `${text}\n\n${line}`;
        }

        let msg = text
            .replace(/\{nombre\}/g, guestName)
            .replace(/\{pareja\}/g, coupleName)
            .replace(/\{lugares\}/g, placesText)
            .replace(/\{lugar\}/g, formattedLocation)
            .replace(/\{link\}/g, `${window.location.origin}/confirmar/ejemplo`);
        if (usesExternalInvitation(event)) {
            msg = externalFirstMessage({
                text: event.external_invitation_text,
                url: event.external_invitation_url,
                missing: missingData(event, { document_number: row.document_number, dietary_restrictions: row.dietary }),
                values: { nombre: guestName, pareja: coupleName, lugar: formattedLocation, lugares: placesText, fecha_limite: 'la fecha indicada' },
            });
        }

        const companions = splitList(row.companions);
        if (companions.length > 0 && !msg.toLowerCase().includes('acompañante')) {
            msg += `\n👥 Acompañantes: ${companions.join(', ')}`;
        }
        if (row.table && !msg.toLowerCase().includes('mesa')) {
            msg += `\n🍽️ Mesa asignada: ${row.table}`;
        }

        if (!/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/i.test(msg)) {
            msg = `${msg.trimEnd()}\n\n🤖 _Soy el asistente automático de confirmaciones de ${coupleName} (chat automático)._`;
        }

        return msg;
    };

    return (
        <div className="space-y-5 animate-fade-in font-sans">
            {/* Editorial Hero Header */}
            <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-24 right-10 w-72 h-72 rounded-full bg-amber-400/10 blur-3xl" />
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="relative z-10 p-6 sm:p-7 flex flex-col lg:flex-row lg:items-center justify-between gap-5">
                    <div className="space-y-2 min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                                <FileSpreadsheet className="w-3 h-3 text-emerald-300" /> Planilla de Invitados
                            </span>
                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-400/25 text-emerald-200 text-[10px] font-semibold">
                                {filledRows.length} invitaciones · {people} personas
                            </span>
                            {errorCount > 0 && (
                                <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-rose-500/20 border border-rose-400/30 text-rose-200 text-[10px] font-semibold">
                                    {errorCount} con errores
                                </span>
                            )}
                        </div>
                        <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight text-white truncate">
                            {event.couple_names || event.title}
                        </h2>
                        <p className="text-xs text-stone-300/85 max-w-2xl leading-relaxed">
                            Pegá filas desde Excel (Ctrl+V) o subí un archivo. Revisá, corregí directamente en la planilla, descargá la revisión para confirmar o importá al evento.
                        </p>
                    </div>

                    {filledRows.length > 0 && (
                        <button
                            type="button"
                            onClick={reset}
                            className="shrink-0 self-start lg:self-auto flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-white/[0.08] hover:bg-white/[0.14] border border-white/15 text-xs font-semibold text-white transition-all cursor-pointer"
                        >
                            <RotateCcw className="w-3.5 h-3.5 text-amber-200" /> Limpiar planilla
                        </button>
                    )}
                </div>
            </div>

            {error && (
                <div className="p-3.5 rounded-2xl bg-rose-50 dark:bg-rose-950/35 border border-rose-200 dark:border-rose-900/60 text-xs text-rose-700 dark:text-rose-300 flex items-center gap-2">
                    <AlertCircle className="w-4 h-4 shrink-0" /> {error}
                </div>
            )}

            {/* The spreadsheet: full width */}
            <div className="p-5 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap gap-2 text-xs font-semibold">
                        <span className="px-3 py-1 rounded-xl bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border border-emerald-200/70 dark:border-emerald-800/60">{filledRows.length} invitaciones</span>
                        <span className="px-3 py-1 rounded-xl bg-teal-50 dark:bg-teal-950/50 text-teal-700 dark:text-teal-300 border border-teal-200/70 dark:border-teal-800/60">{people} personas</span>
                        {errorCount > 0 && <span className="px-3 py-1 rounded-xl bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300 border border-rose-200/70 dark:border-rose-800/60">{errorCount} filas con errores (en rojo)</span>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={() => gridInputRef.current?.click()}
                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#2B1820] hover:bg-[#3F202C] text-amber-100 text-xs font-semibold shadow-sm transition-all cursor-pointer"
                            title="Cargar un Excel en esta planilla (.xlsx, .xls, .csv)"
                        >
                            <Upload className="w-3.5 h-3.5 text-amber-300" /> Subir Excel
                        </button>
                        <input
                            ref={gridInputRef}
                            type="file"
                            accept=".xlsx,.xls,.csv"
                            className="hidden"
                            onChange={(e) => { if (e.target.files?.[0]) readFile(e.target.files[0]); e.target.value = ''; }}
                        />
                        <button
                            type="button"
                            onClick={applyFillGenericCompanions}
                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-stone-100 dark:bg-zinc-900 hover:bg-stone-200/80 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-200 border border-stone-200/80 dark:border-zinc-700 text-xs font-semibold transition-colors cursor-pointer"
                            title="Si una invitación tiene total mayor a 1 pero no tiene nombres de acompañantes, genera 'Acompañante 1, 2...'"
                        >
                            <Users className="w-3.5 h-3.5 text-indigo-500" /> Completar acompañantes vacíos
                        </button>
                        <button
                            type="button"
                            onClick={download}
                            disabled={filledRows.length === 0}
                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-45 text-white text-xs font-semibold shadow-sm transition-colors cursor-pointer"
                            title="Descarga el Excel corregido con hoja de Resumen y Observaciones para enviar a confirmar"
                        >
                            <Download className="w-3.5 h-3.5" /> Descargar Excel
                        </button>
                        <button
                            type="button"
                            onClick={openReviewModal}
                            disabled={filledRows.length === 0}
                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 disabled:opacity-45 text-zinc-950 text-xs font-bold shadow-sm transition-colors cursor-pointer"
                            title="Descargar la lista corregida y preparar el mensaje de WhatsApp para pedir confirmación antes de importar"
                        >
                            <Send className="w-3.5 h-3.5" /> Enviar a confirmar
                        </button>
                    </div>
                </div>

                {/* Companions in their own rows, same phone twice: suggested fix */}
                {suggestion?.changes.length > 0 && (
                    <div className="p-4 rounded-2xl border border-sky-200 dark:border-sky-900/50 bg-sky-50/70 dark:bg-sky-950/20 flex flex-col md:flex-row md:items-start justify-between gap-3">
                        <div className="text-xs text-sky-900 dark:text-sky-200 space-y-1 flex-1 min-w-0">
                            <div className="font-black">Detectamos {suggestion.changes.length} {suggestion.changes.length === 1 ? 'corrección' : 'correcciones'} que se pueden aplicar solas:</div>
                            <div className={showAllSuggestions ? "max-h-48 overflow-y-auto space-y-0.5 pr-2" : "space-y-0.5"}>
                                {(showAllSuggestions ? suggestion.changes : suggestion.changes.slice(0, 4)).map((c, i) => <div key={i}>• {c}</div>)}
                            </div>
                            {suggestion.changes.length > 4 && (
                                <button
                                    type="button"
                                    onClick={() => setShowAllSuggestions((v) => !v)}
                                    className="text-sky-700 dark:text-sky-300 font-bold hover:underline cursor-pointer inline-flex items-center gap-1 pt-0.5 text-xs"
                                >
                                    {showAllSuggestions ? (
                                        <>
                                            <ChevronUp className="w-3.5 h-3.5" /> Ver menos
                                        </>
                                    ) : (
                                        <>
                                            <ChevronDown className="w-3.5 h-3.5" /> … y {suggestion.changes.length - 4} más (ver todas)
                                        </>
                                    )}
                                </button>
                            )}
                        </div>
                        <button onClick={applyAutoFix} className="shrink-0 px-4 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-black shadow-sm transition-colors">
                            Unir acompañantes y duplicados
                        </button>
                    </div>
                )}

                {fixReport && (
                    <div className="p-4 rounded-2xl border border-emerald-200 dark:border-emerald-900/50 bg-emerald-50/70 dark:bg-emerald-950/20 text-xs space-y-1 relative">
                        <button onClick={() => setFixReport(null)} className="absolute top-2 right-2 p-1 text-zinc-400 hover:text-zinc-700"><X className="w-4 h-4" /></button>
                        <div className="font-black text-emerald-800 dark:text-emerald-300">✅ {fixReport.changes.length} {fixReport.changes.length === 1 ? 'corrección aplicada' : 'correcciones aplicadas'}</div>
                        <div className="max-h-28 overflow-y-auto text-emerald-900 dark:text-emerald-200">
                            {fixReport.changes.map((c, i) => <div key={i}>• {c}</div>)}
                        </div>
                        {fixReport.pending.length > 0 && (
                            <div className="pt-2 text-amber-800 dark:text-amber-300">
                                <div className="font-black">Para decidir vos ({fixReport.pending.length}):</div>
                                {fixReport.pending.map((c, i) => <div key={i}>• {c}</div>)}
                            </div>
                        )}
                    </div>
                )}

                <SpreadsheetGrid
                    columns={COLUMNS}
                    rows={grid}
                    onChange={setGrid}
                    errors={rowErrors}
                    rowLabels={grid.map((r, i) => r._row ?? (i + 1))}
                    cellHint={companionCellHint(grid, setGrid)}
                    beforeColumns={{
                        label: 'Invitación',
                        width: 140,
                        render: (row) => {
                            const hasName = Boolean(String(row.name || '').trim());
                            return (
                                <button
                                    type="button"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        setPreviewGuestRow(row);
                                        setCopiedMessage(false);
                                    }}
                                    disabled={!hasName}
                                    className="inline-flex items-center justify-center gap-1.5 px-2.5 py-1 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 hover:bg-emerald-100 dark:hover:bg-emerald-900/60 text-emerald-700 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-800 text-[11px] font-bold transition-all disabled:opacity-25 disabled:pointer-events-none shadow-xs"
                                    title={hasName ? `Ver cómo le llegará la invitación a ${cleanGuestName(row.name)}` : 'Escribí el nombre para ver la vista previa'}
                                >
                                    <MessageSquare className="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400 shrink-0" />
                                    <span>Ver invitación</span>
                                </button>
                            );
                        }
                    }}
                />

                <p className="text-[11px] text-zinc-500">
                    <strong>Total Personas</strong> incluye al titular (un 2 = el invitado + 1 acompañante). <strong>Acompañantes Niños</strong> son los niños dentro de ese total. Los nombres de acompañantes y los otros teléfonos van separados por coma. Pasá el mouse sobre una fila en rojo para ver qué tiene mal. Podés arrastrar el borde derecho de cualquier columna para cambiar su ancho.
                </p>

                <div className="flex flex-col sm:flex-row items-center justify-between gap-3 p-4 rounded-2xl bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800">
                    <span className="text-[11px] text-zinc-500 flex items-center gap-1.5">
                        {!isEventActive
                            ? 'Este evento ya finalizó o está inactivo: no se pueden importar invitados (solo podés revisar o descargar el Excel).'
                            : canImport
                                ? <><CheckCircle2 className="w-4 h-4 text-emerald-600" /> La lista cuadra. Revisala y tocá Importar.</>
                                : errorCount > 0
                                    ? `Corregí las ${errorCount} filas en rojo para poder importar.`
                                    : 'Completá al menos una invitación.'}
                    </span>
                    <button
                        onClick={importList}
                        disabled={!canImport || importing}
                        className="flex items-center gap-2 px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black disabled:opacity-50 transition-colors shadow-sm"
                    >
                        <Users className="w-4 h-4" /> {importing ? 'Importando...' : `Importar ${filledRows.length} invitaciones`}
                    </button>
                </div>
            </div>

            {/* Modal: Vista previa real de cómo le llegará la invitación de WhatsApp */}
            {previewGuestRow && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-zinc-950/80 backdrop-blur-md animate-fade-in">
                    <div className="bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 rounded-3xl w-full max-w-lg shadow-2xl overflow-hidden flex flex-col max-h-[92vh]">
                        {/* WhatsApp Header */}
                        <div className="bg-[#075e54] text-white p-3.5 flex items-center justify-between shrink-0 shadow-sm">
                            <div className="flex items-center gap-3 min-w-0">
                                <div className="w-10 h-10 rounded-full bg-emerald-700/80 flex items-center justify-center font-bold text-white shrink-0 border border-white/20 text-sm">
                                    {cleanGuestName(previewGuestRow.name)?.[0]?.toUpperCase() || 'I'}
                                </div>
                                <div className="min-w-0">
                                    <div className="font-bold text-sm truncate">{cleanGuestName(previewGuestRow.name)}</div>
                                    <div className="text-[11px] text-emerald-100/90 truncate flex items-center gap-1.5">
                                        <span>{previewGuestRow.phone || 'Sin número asignado'}</span>
                                        <span>•</span>
                                        <span>{toInt(previewGuestRow.total, 1) === 1 ? 'Válido 1 persona' : `Válido ${toInt(previewGuestRow.total, 1)} personas`}</span>
                                    </div>
                                </div>
                            </div>
                            <button
                                onClick={() => setPreviewGuestRow(null)}
                                className="p-1.5 rounded-xl hover:bg-white/10 text-white/90 hover:text-white transition-colors"
                                title="Cerrar vista previa"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        {/* Info Bar */}
                        <div className="bg-emerald-50 dark:bg-emerald-950/30 px-4 py-2 border-b border-emerald-100 dark:border-emerald-900/40 flex flex-wrap items-center justify-between gap-2 text-[11px] text-emerald-900 dark:text-emerald-200">
                            <span className="flex items-center gap-1.5 font-bold">
                                <Smartphone className="w-3.5 h-3.5 text-emerald-600" /> Vista previa del mensaje de WhatsApp
                            </span>
                            {previewGuestRow.table && (
                                <span className="font-semibold text-emerald-700 dark:text-emerald-300">
                                    Mesa: {previewGuestRow.table}
                                </span>
                            )}
                        </div>

                        {/* WhatsApp Chat Body */}
                        <div className="flex-1 overflow-y-auto p-4 bg-[#efeae2] dark:bg-[#0b141a] space-y-3">
                            <div className="text-center">
                                <span className="inline-block px-3 py-1 rounded-lg bg-[#ffeecd] dark:bg-zinc-800/90 text-[#54656f] dark:text-zinc-400 text-[10px] shadow-xs">
                                    🔒 Los mensajes están cifrados de extremo a extremo
                                </span>
                            </div>

                            <div className="text-center">
                                <span className="inline-block px-2.5 py-0.5 rounded-lg bg-white/80 dark:bg-zinc-800 text-[10px] text-zinc-600 dark:text-zinc-400 font-bold uppercase shadow-xs">
                                    Hoy
                                </span>
                            </div>

                            {/* Message Bubble */}
                            <div className="max-w-[88%] mr-auto rounded-2xl rounded-tl-sm bg-white dark:bg-[#1f2c34] text-zinc-900 dark:text-zinc-100 shadow-md border border-black/5 dark:border-white/5 overflow-hidden">
                                {(event?.cover_photo_url || event?.cover_photo_path) && (
                                    <div className="w-full max-h-56 overflow-hidden bg-zinc-900 flex items-center justify-center">
                                        <img
                                            src={event.cover_photo_url || `/storage/${event.cover_photo_path}`}
                                            alt="Flyer del evento"
                                            className="w-full object-cover max-h-56"
                                        />
                                    </div>
                                )}

                                <div className="p-3 text-xs whitespace-pre-line leading-relaxed font-sans select-text">
                                    {formatWhatsAppInvitation(previewGuestRow)}
                                    <div className="text-right text-[10px] text-zinc-400 mt-1.5 flex items-center justify-end gap-1 select-none">
                                        <span>14:25</span>
                                        <span className="text-[#53bdeb] font-black">✓✓</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* Footer Actions */}
                        <div className="p-3.5 bg-white dark:bg-zinc-900 border-t border-zinc-200 dark:border-zinc-800 flex flex-wrap items-center justify-between gap-2 shrink-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        navigator.clipboard.writeText(formatWhatsAppInvitation(previewGuestRow));
                                        setCopiedMessage(true);
                                        setTimeout(() => setCopiedMessage(false), 2000);
                                    }}
                                    className="flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-zinc-200 dark:border-zinc-700 text-xs font-bold text-zinc-700 dark:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition-colors"
                                >
                                    {copiedMessage ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                    <span>{copiedMessage ? 'Copiado al portapapeles' : 'Copiar texto'}</span>
                                </button>

                                {previewGuestRow.phone && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const cleanPhone = previewGuestRow.phone.replace(/[^\d]/g, '');
                                            const text = encodeURIComponent(formatWhatsAppInvitation(previewGuestRow));
                                            window.open(`https://api.whatsapp.com/send?phone=${cleanPhone}&text=${text}`, '_blank');
                                        }}
                                        className="flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-colors shadow-xs"
                                        title="Abrir un chat de prueba en WhatsApp con este mensaje"
                                    >
                                        <ExternalLink className="w-3.5 h-3.5" />
                                        <span>Probar en WhatsApp</span>
                                    </button>
                                )}
                            </div>

                            <button
                                type="button"
                                onClick={() => setPreviewGuestRow(null)}
                                className="px-4 py-1.5 rounded-xl bg-zinc-100 dark:bg-zinc-800 hover:bg-zinc-200 dark:hover:bg-zinc-700 text-xs font-bold text-zinc-700 dark:text-zinc-300 transition-colors"
                            >
                                Cerrar
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Modal: Descargar lista corregida y enviar mensaje para pedir confirmación antes de importar */}
            {reviewModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-zinc-950/80 backdrop-blur-md animate-fade-in">
                    <div className="bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 rounded-3xl w-full max-w-xl shadow-2xl overflow-hidden flex flex-col max-h-[92vh]">
                        <div className="p-4 border-b border-zinc-200 dark:border-zinc-800 flex items-center justify-between gap-3">
                            <div>
                                <h3 className="text-base font-black text-zinc-900 dark:text-white flex items-center gap-2">
                                    <FileSpreadsheet className="w-5 h-5 text-emerald-600" /> Enviar lista para confirmar
                                </h3>
                                <p className="text-[11px] text-zinc-500 dark:text-zinc-400">
                                    Descargá el Excel revisado y mandalo por WhatsApp para que los anfitriones den su OK antes de enviar las invitaciones.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setReviewModalOpen(false)}
                                className="p-1.5 rounded-xl text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-800"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="p-4 space-y-4 overflow-y-auto">
                            {/* Resumen rápido de lo que lleva el Excel */}
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center">
                                <div className="p-2.5 rounded-2xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-900/50">
                                    <div className="text-lg font-black text-emerald-700 dark:text-emerald-300">{reviewData.stats.invitations}</div>
                                    <div className="text-[10px] font-bold text-emerald-800/80 dark:text-emerald-200/80">Invitaciones</div>
                                </div>
                                <div className="p-2.5 rounded-2xl bg-teal-50 dark:bg-teal-950/40 border border-teal-200 dark:border-teal-900/50">
                                    <div className="text-lg font-black text-teal-700 dark:text-teal-300">{reviewData.stats.totalPeople}</div>
                                    <div className="text-[10px] font-bold text-teal-800/80 dark:text-teal-200/80">Personas</div>
                                </div>
                                <div className="p-2.5 rounded-2xl bg-sky-50 dark:bg-sky-950/40 border border-sky-200 dark:border-sky-900/50">
                                    <div className="text-lg font-black text-sky-700 dark:text-sky-300">{fixReport?.changes?.length || 0}</div>
                                    <div className="text-[10px] font-bold text-sky-800/80 dark:text-sky-200/80">Correcciones</div>
                                </div>
                                <div className={`p-2.5 rounded-2xl border ${reviewData.stats.errorRows > 0 ? 'bg-rose-50 dark:bg-rose-950/40 border-rose-200 dark:border-rose-900/50' : 'bg-zinc-50 dark:bg-zinc-800/60 border-zinc-200 dark:border-zinc-700'}`}>
                                    <div className={`text-lg font-black ${reviewData.stats.errorRows > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-zinc-700 dark:text-zinc-200'}`}>{reviewData.stats.errorRows}</div>
                                    <div className={`text-[10px] font-bold ${reviewData.stats.errorRows > 0 ? 'text-rose-800/80 dark:text-rose-200/80' : 'text-zinc-500 dark:text-zinc-400'}`}>Errores en rojo</div>
                                </div>
                            </div>

                            {/* Paso 1: Descargar Excel */}
                            <div className="p-3.5 rounded-2xl bg-emerald-50/70 dark:bg-emerald-950/20 border border-emerald-200 dark:border-emerald-900/50 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div className="text-xs text-emerald-900 dark:text-emerald-200 space-y-0.5">
                                    <div className="font-black">1. Descargá el Excel listo para revisión</div>
                                    <div className="text-[11px] opacity-90">
                                        Incluye las hojas <strong>Invitados</strong> (editable para volver a subir), <strong>Resumen y Revisión</strong>{reviewData.stats.observationsCount > 0 ? <> y <strong>Observaciones y Cambios</strong> ({reviewData.stats.observationsCount})</> : null}.
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={download}
                                    className="shrink-0 flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black shadow-sm transition-colors"
                                >
                                    <Download className="w-4 h-4" /> Descargar Excel
                                </button>
                            </div>

                            {/* Paso 2: Mensaje listo para WhatsApp */}
                            <div className="space-y-1.5">
                                <label className="block text-xs font-black text-zinc-700 dark:text-zinc-200">
                                    2. Mensaje para enviar junto con el archivo
                                </label>
                                <textarea
                                    value={reviewMessage}
                                    onChange={(e) => setReviewMessage(e.target.value)}
                                    rows={9}
                                    className="w-full rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-950/60 p-3 text-xs text-zinc-800 dark:text-zinc-100 leading-relaxed focus:outline-none focus:ring-2 focus:ring-emerald-500"
                                />
                                <p className="text-[10px] text-zinc-500 dark:text-zinc-400">
                                    Tip: al abrir WhatsApp, elegí el chat de los anfitriones y adjuntá el archivo Excel recién descargado.
                                </p>
                            </div>
                        </div>

                        <div className="p-3.5 bg-zinc-50 dark:bg-zinc-900/80 border-t border-zinc-200 dark:border-zinc-800 flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        navigator.clipboard.writeText(reviewMessage);
                                        setCopiedReviewMsg(true);
                                        setTimeout(() => setCopiedReviewMsg(false), 2000);
                                    }}
                                    className="flex items-center gap-1.5 px-3 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 text-xs font-bold text-zinc-700 dark:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-700 transition-colors"
                                >
                                    {copiedReviewMsg ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                    <span>{copiedReviewMsg ? 'Mensaje copiado' : 'Copiar mensaje'}</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        window.open(`https://api.whatsapp.com/send?text=${encodeURIComponent(reviewMessage)}`, '_blank');
                                    }}
                                    className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black transition-colors shadow-xs"
                                >
                                    <ExternalLink className="w-3.5 h-3.5" />
                                    <span>Abrir en WhatsApp</span>
                                </button>
                            </div>
                            <button
                                type="button"
                                onClick={() => setReviewModalOpen(false)}
                                className="px-4 py-2 rounded-xl bg-zinc-200/70 dark:bg-zinc-800 hover:bg-zinc-200 dark:hover:bg-zinc-700 text-xs font-bold text-zinc-700 dark:text-zinc-300 transition-colors"
                            >
                                Cerrar
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
