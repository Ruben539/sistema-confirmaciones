import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Ticket, ScanLine, Printer, List, CheckCircle2, AlertTriangle, XCircle, Download, Power, Search, Undo2, Ban, UserCheck, Users } from 'lucide-react';
import { apiFetch } from '../api';
import { printHtml } from '../eventDocuments';
import { BRACELET_THEMES, buildBraceletSheet, downloadBraceletsCsv } from '../braceletSheet';
import ConfirmModal from './ConfirmModal';

const inputClass = 'w-full text-xs rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 text-zinc-900 dark:text-white p-3 font-medium outline-none focus:ring-2 focus:ring-rose-500';
const cardClass = 'bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 rounded-3xl p-5 sm:p-6 shadow-sm';
const primaryButton = 'inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-[#2B1820] via-[#4A2230] to-rose-700 hover:brightness-110 text-amber-100 text-xs font-bold disabled:opacity-50 cursor-pointer transition-all';
const secondaryButton = 'inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl border border-stone-300 dark:border-zinc-700 text-xs font-semibold text-stone-700 dark:text-zinc-300 hover:bg-stone-50 dark:hover:bg-zinc-800 disabled:opacity-50 cursor-pointer transition-all';

const STATUS_LABELS = { available: 'Disponible', assigned: 'Entregada', revoked: 'Anulada' };
const CATEGORY_LABELS = { adult: 'Adulto', youth: 'Joven', child: 'Niño/a' };
const BRACELET_PREFIX = 'PUL-';

const isBraceletCode = (text) => text.trim().toUpperCase().startsWith(BRACELET_PREFIX);
const errorOf = (json, fallback) => (json?.errors ? Object.values(json.errors).flat()[0] : json?.message) || fallback;

/**
 * Access bracelets of the event: printing batches (planner) and the door (planner and hostess).
 * At the door a single field takes everything a scanner reads: a guest's pass shows the people of the
 * invitation, and then each bracelet scanned goes to the next person without one. With nobody waiting
 * for a bracelet, scanning one validates it (entry / re-entry).
 */
export default function BraceletsPanel({ event, user, guests = [], showToast, onGuestsChanged }) {
    const isHostess = user?.role === 'hostess';
    const isEventActive = event?.is_active !== false;
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [view, setView] = useState('door');

    const toast = (msg) => msg && showToast && showToast(msg);

    const load = async () => {
        if (!event?.id) return;
        const { ok, json } = await apiFetch(`/api/events/${event.id}/bracelets`);
        if (ok && json) setData(json);
        setLoading(false);
    };

    useEffect(() => {
        setLoading(true);
        setData(null);
        load();
    }, [event?.id]);

    const changeMode = async (mode) => {
        const { ok, json } = await apiFetch(`/api/events/${event.id}/bracelets/settings`, { method: 'PUT', body: JSON.stringify({ mode }) });
        toast(errorOf(json, ok ? '' : 'No se pudo cambiar la configuración.'));
        if (ok) load();
    };

    if (!event) {
        return <div className={`${cardClass} text-center text-xs text-stone-500`}>Elegí un evento para gestionar sus pulseras.</div>;
    }
    if (loading || !data) {
        return <div className="p-12 text-center text-xs text-stone-500">Cargando pulseras...</div>;
    }

    const enabled = data.mode !== 'none';
    const summary = data.summary;

    return (
        <div className="space-y-6 animate-fade-in font-sans">
            <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="relative z-10 p-6 sm:p-7 flex flex-col lg:flex-row lg:items-center justify-between gap-5">
                    <div className="space-y-2">
                        <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                            <Ticket className="w-3 h-3" /> Control de acceso
                        </span>
                        <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight">Pulseras de invitados</h2>
                        <p className="text-xs text-stone-300/85 max-w-2xl leading-relaxed">
                            Cada invitado recibe su pulsera en la puerta (o ya impresa con su nombre). Escanearla valida que está en la lista,
                            registra su ingreso y permite reingresar sin volver a contarlo.
                        </p>
                    </div>
                    {enabled && (
                        <div className="grid grid-cols-4 gap-2 shrink-0">
                            {[
                                [summary.checked_in, 'Ingresaron'],
                                [summary.assigned, 'Entregadas'],
                                [summary.available, 'Disponibles'],
                                [summary.revoked, 'Anuladas'],
                            ].map(([value, label]) => (
                                <div key={label} className="px-3 py-2.5 rounded-2xl bg-white/[0.06] border border-white/10 text-center min-w-[78px]">
                                    <div className="text-xl font-bold text-amber-100">{value}</div>
                                    <div className="text-[9px] uppercase tracking-[0.14em] text-stone-300/80">{label}</div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {!enabled ? (
                <div className={`${cardClass} text-center space-y-4 py-10`}>
                    <div className="w-14 h-14 rounded-2xl bg-stone-100 dark:bg-zinc-900 border border-stone-200/80 dark:border-zinc-800 flex items-center justify-center mx-auto">
                        <Ticket className="w-6 h-6 text-stone-400" />
                    </div>
                    <p className="font-serif-luxury font-semibold text-stone-900 dark:text-stone-100 text-lg">Este evento no usa pulseras</p>
                    {isHostess ? (
                        <p className="text-xs text-stone-500 max-w-sm mx-auto">La organizadora todavía no activó las pulseras. Acreditá con el pase QR desde la app.</p>
                    ) : (
                        <>
                            <p className="text-xs text-stone-500 max-w-md mx-auto">
                                Ideal para bodas, cumpleaños y cenas: los invitados se identifican con la pulsera durante todo el evento.
                                El pase QR de WhatsApp sigue funcionando igual.
                            </p>
                            <button type="button" disabled={!isEventActive} onClick={() => changeMode('access')} className={primaryButton}>
                                <Power className="w-4 h-4" /> Activar pulseras de acceso
                            </button>
                        </>
                    )}
                </div>
            ) : (
                <>
                    <div className="flex flex-wrap gap-2">
                        {[
                            ['door', 'Puerta', ScanLine],
                            ...(!isHostess ? [['print', 'Generar e imprimir', Printer]] : []),
                            ['list', 'Todas las pulseras', List],
                        ].map(([id, label, Icon]) => (
                            <button
                                key={id}
                                type="button"
                                onClick={() => setView(id)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs font-semibold border transition-all cursor-pointer ${view === id
                                    ? 'bg-[#2B1820] text-amber-100 border-[#2B1820]'
                                    : 'border-stone-200 dark:border-zinc-700 text-stone-600 dark:text-zinc-300 hover:bg-stone-50 dark:hover:bg-zinc-800'}`}
                            >
                                <Icon className="w-4 h-4" /> {label}
                            </button>
                        ))}
                        {!isHostess && (
                            <button type="button" onClick={() => changeMode('none')} disabled={!isEventActive} className={`${secondaryButton} ml-auto`}>
                                <Power className="w-4 h-4" /> Desactivar
                            </button>
                        )}
                    </div>

                    {view === 'door' && (
                        <DoorStation event={event} guests={guests} isEventActive={isEventActive} toast={toast} onChanged={() => { load(); onGuestsChanged && onGuestsChanged(); }} />
                    )}
                    {view === 'print' && !isHostess && (
                        <PrintStation event={event} batches={data.batches} isEventActive={isEventActive} toast={toast} onChanged={load} />
                    )}
                    {view === 'list' && (
                        <BraceletList bracelets={data.bracelets} isEventActive={isEventActive} toast={toast} onChanged={load} />
                    )}
                </>
            )}
        </div>
    );
}

function ScanResult({ result }) {
    if (!result) return null;
    const tone = result.ok
        ? { box: 'bg-emerald-50 border-emerald-300 text-emerald-900 dark:bg-emerald-950/40 dark:border-emerald-800 dark:text-emerald-100', Icon: CheckCircle2, icon: 'text-emerald-600' }
        : result.warning
            ? { box: 'bg-amber-50 border-amber-300 text-amber-900 dark:bg-amber-950/40 dark:border-amber-800 dark:text-amber-100', Icon: AlertTriangle, icon: 'text-amber-600' }
            : { box: 'bg-rose-50 border-rose-300 text-rose-900 dark:bg-rose-950/40 dark:border-rose-800 dark:text-rose-100', Icon: XCircle, icon: 'text-rose-600' };

    return (
        <div className={`rounded-2xl border-2 p-4 flex items-start gap-3 ${tone.box}`}>
            <tone.Icon className={`w-8 h-8 shrink-0 ${tone.icon}`} />
            <div className="space-y-1">
                <p className="text-sm font-bold leading-snug">{result.message}</p>
                {result.detail && <p className="text-xs opacity-80">{result.detail}</p>}
            </div>
        </div>
    );
}

function DoorStation({ event, guests, isEventActive, toast, onChanged }) {
    const inputRef = useRef(null);
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);
    const [door, setDoor] = useState(null); // { guest, people } of the invitation being handed bracelets
    const [selectedKey, setSelectedKey] = useState(null);
    const [search, setSearch] = useState('');

    const focusTimerRef = useRef(null);
    const focusInput = () => {
        clearTimeout(focusTimerRef.current);
        focusTimerRef.current = setTimeout(() => inputRef.current?.focus(), 50);
    };
    useEffect(() => {
        focusInput();
        return () => clearTimeout(focusTimerRef.current);
    }, []);

    const nextWithoutBracelet = (people) => people.find(p => !p.bracelet)?.key ?? null;

    const showGuest = (json) => {
        setDoor({ guest: json.guest, people: json.people, canEnter: json.can_enter });
        setSelectedKey(json.can_enter ? nextWithoutBracelet(json.people) : null);
    };

    const lookup = async (payload) => {
        const { ok, json } = await apiFetch(`/api/events/${event.id}/bracelets/lookup`, { method: 'POST', body: JSON.stringify(payload) });
        if (ok && json) {
            showGuest(json);
            setResult(json.can_enter
                ? null
                : { ok: false, message: `${json.guest.name} figura como "No asistirá".`, detail: 'No entregar pulseras sin consultar a la organizadora.' });
        } else {
            setDoor(null);
            setResult({ ok: false, message: errorOf(json, 'No se encontró el invitado.') });
        }
    };

    const link = async (braceletCode) => {
        const person = door.people.find(p => p.key === selectedKey);
        const { ok, json } = await apiFetch(`/api/events/${event.id}/bracelets/link`, {
            method: 'POST',
            body: JSON.stringify({ guest_id: door.guest.id, person: person?.unnamed ? 'unnamed' : selectedKey, code: braceletCode }),
        });
        if (ok && json) {
            showGuest(json);
            setResult({ ok: true, message: json.message, detail: `${json.guest.inside} de ${json.guest.group} personas de la invitación adentro.` });
            onChanged();
        } else {
            setResult({ ok: false, message: errorOf(json, 'No se pudo entregar la pulsera.') });
        }
    };

    const validate = async (braceletCode) => {
        const { json } = await apiFetch('/api/bracelets/scan', { method: 'POST', body: JSON.stringify({ code: braceletCode }) });
        if (json?.success) {
            const person = json.person || {};
            setResult({
                ok: true,
                message: json.message,
                detail: [person.category && CATEGORY_LABELS[person.category], `${json.inside} de ${json.group} de la invitación adentro`].filter(Boolean).join(' · '),
            });
            if (json.status === 'success') onChanged();
        } else {
            setResult({ ok: false, warning: json?.status === 'unassigned', message: json?.message || 'No se pudo validar la pulsera.' });
        }
    };

    const handleScan = async (e) => {
        e.preventDefault();
        const text = code.trim();
        if (!text || busy) return;
        setBusy(true);
        setCode('');
        try {
            if (!isBraceletCode(text)) {
                await lookup({ pass: text });
            } else if (door && selectedKey) {
                await link(text);
            } else {
                await validate(text);
            }
        } finally {
            setBusy(false);
            focusInput();
        }
    };

    const matches = useMemo(() => {
        const term = search.trim().toLowerCase();
        if (term.length < 2) return [];
        return guests.filter(g => g.name?.toLowerCase().includes(term) || g.companions?.toLowerCase().includes(term)).slice(0, 8);
    }, [search, guests]);

    const waitingFor = door?.people.find(p => p.key === selectedKey);

    return (
        <div className="grid grid-cols-1 xl:grid-cols-5 gap-6">
            <div className={`${cardClass} xl:col-span-3 space-y-4`}>
                <div>
                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">Escáner de puerta</h3>
                    <p className="text-xs text-stone-500 dark:text-zinc-400 mt-1">
                        Usá un lector QR USB/Bluetooth o tipeá el código. Pase del invitado → se muestra su grupo. Pulsera → se entrega a la persona
                        marcada o, si no hay nadie esperando, se valida.
                    </p>
                </div>
                <form onSubmit={handleScan} className="flex gap-2">
                    <input
                        ref={inputRef}
                        value={code}
                        onChange={(e) => setCode(e.target.value)}
                        disabled={!isEventActive}
                        className={`${inputClass} text-base font-mono`}
                        placeholder={waitingFor ? `Escaneá la pulsera de ${waitingFor.name}` : 'Escaneá un pase o una pulsera'}
                        autoComplete="off"
                    />
                    <button disabled={busy || !isEventActive} className={primaryButton}>
                        <ScanLine className="w-4 h-4" /> {busy ? '...' : 'Leer'}
                    </button>
                </form>
                {!isEventActive && <p className="text-xs font-semibold text-rose-600">El evento no está activo: no se pueden acreditar ingresos.</p>}

                <ScanResult result={result} />

                {door && (
                    <div className="rounded-2xl border border-stone-200 dark:border-zinc-800 overflow-hidden">
                        <div className="flex items-center justify-between gap-3 px-4 py-3 bg-stone-50 dark:bg-zinc-900/70">
                            <div>
                                <p className="text-sm font-bold text-stone-900 dark:text-stone-100">{door.guest.name}</p>
                                <p className="text-[11px] text-stone-500">
                                    {door.guest.table_number || 'Sin mesa'} · {door.guest.inside} de {door.guest.group} adentro
                                </p>
                            </div>
                            <button type="button" onClick={() => { setDoor(null); setSelectedKey(null); setResult(null); focusInput(); }} className={secondaryButton}>
                                Terminar
                            </button>
                        </div>
                        <ul className="divide-y divide-stone-100 dark:divide-zinc-800">
                            {door.people.map(person => {
                                const selected = person.key === selectedKey;
                                return (
                                    <li key={person.key}>
                                        <button
                                            type="button"
                                            disabled={Boolean(person.bracelet) || !door.canEnter}
                                            onClick={() => { setSelectedKey(person.key); focusInput(); }}
                                            className={`w-full flex items-center justify-between gap-3 px-4 py-3 text-left transition-all ${selected ? 'bg-amber-50 dark:bg-amber-950/30' : 'hover:bg-stone-50 dark:hover:bg-zinc-900/50'} disabled:cursor-default`}
                                        >
                                            <span className="min-w-0">
                                                <span className="block text-xs font-semibold text-stone-900 dark:text-stone-100 truncate">{person.name}</span>
                                                <span className="block text-[11px] text-stone-500">
                                                    {[person.document_number && `CI ${person.document_number}`, person.category && CATEGORY_LABELS[person.category], person.table_number].filter(Boolean).join(' · ') || '—'}
                                                </span>
                                            </span>
                                            <span className="flex items-center gap-2 shrink-0">
                                                {person.inside && <span className="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300 text-[10px] font-bold">Adentro</span>}
                                                {person.bracelet ? (
                                                    <span className="px-2 py-0.5 rounded-full bg-stone-200 dark:bg-zinc-800 text-stone-700 dark:text-zinc-300 text-[10px] font-mono font-bold">••••{person.bracelet.last4}</span>
                                                ) : selected ? (
                                                    <span className="px-2 py-0.5 rounded-full bg-amber-200 text-amber-900 text-[10px] font-bold animate-pulse">Escaneá su pulsera</span>
                                                ) : (
                                                    <span className="text-[10px] text-stone-400">Sin pulsera</span>
                                                )}
                                            </span>
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                )}
            </div>

            <div className={`${cardClass} xl:col-span-2 space-y-3`}>
                <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 flex items-center gap-2">
                    <Users className="w-4 h-4" /> Buscar por nombre
                </h3>
                <p className="text-xs text-stone-500 dark:text-zinc-400">Si el invitado no tiene su pase a mano, buscalo en la lista.</p>
                <div className="relative">
                    <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                    <input value={search} onChange={(e) => setSearch(e.target.value)} className={`${inputClass} pl-9`} placeholder="Nombre o acompañante" />
                </div>
                <ul className="space-y-1.5">
                    {matches.map(guest => (
                        <li key={guest.id}>
                            <button
                                type="button"
                                onClick={() => { setSearch(''); lookup({ guest_id: guest.id }); focusInput(); }}
                                className="w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl border border-stone-200 dark:border-zinc-800 hover:bg-stone-50 dark:hover:bg-zinc-900 text-left cursor-pointer"
                            >
                                <span className="min-w-0">
                                    <span className="block text-xs font-semibold text-stone-900 dark:text-stone-100 truncate">{guest.name}</span>
                                    <span className="block text-[11px] text-stone-500 truncate">{guest.table_number || 'Sin mesa'}{guest.companions ? ` · ${guest.companions}` : ''}</span>
                                </span>
                                <UserCheck className="w-4 h-4 text-stone-400 shrink-0" />
                            </button>
                        </li>
                    ))}
                    {search.trim().length >= 2 && matches.length === 0 && <li className="text-xs text-stone-500 px-1">Sin coincidencias.</li>}
                </ul>
            </div>
        </div>
    );
}

function PrintStation({ event, batches, isEventActive, toast, onChanged }) {
    const [quantity, setQuantity] = useState(50);
    const [batchName, setBatchName] = useState('');
    const [busy, setBusy] = useState(false);
    const [doc, setDoc] = useState(null);
    const [options, setOptions] = useState({ themeId: 'event', title: '', label: '', footer: '', showTable: true });

    const html = useMemo(() => (doc ? buildBraceletSheet(doc, options) : ''), [doc, options]);

    const request = async (url, body, fallback) => {
        setBusy(true);
        const { ok, json } = await apiFetch(url, { method: 'POST', body: JSON.stringify(body) });
        setBusy(false);
        if (ok && json?.document) {
            setDoc(json.document);
            toast(json.message);
            onChanged();
        } else {
            toast(errorOf(json, fallback));
        }
    };

    const generateBlank = (e) => {
        e.preventDefault();
        request(`/api/events/${event.id}/bracelets/batch`, { quantity: Number(quantity), batch: batchName || null }, 'No se pudo generar el lote.');
    };

    return (
        <div className="grid grid-cols-1 xl:grid-cols-5 gap-6">
            <div className="xl:col-span-2 space-y-6">
                <form onSubmit={generateBlank} className={`${cardClass} space-y-3`}>
                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">Lote en blanco</h3>
                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                        Pulseras sin nombre: en la puerta se escanea el pase y cada pulsera queda asignada a una persona. Tolera cambios de último momento.
                    </p>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Cantidad</label>
                            <input type="number" min={1} max={500} required value={quantity} onChange={(e) => setQuantity(e.target.value)} className={inputClass} />
                        </div>
                        <div>
                            <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Nombre del lote</label>
                            <input maxLength={60} value={batchName} onChange={(e) => setBatchName(e.target.value)} className={inputClass} placeholder="Automático" />
                        </div>
                    </div>
                    <button disabled={busy || !isEventActive} className={`${primaryButton} w-full`}>
                        <Ticket className="w-4 h-4" /> Generar lote
                    </button>
                </form>

                <div className={`${cardClass} space-y-3`}>
                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">Pulseras nominales</h3>
                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                        Una por cada persona confirmada, con su nombre y mesa, ordenadas por mesa. Si se suman confirmaciones, volvé a generar:
                        solo se crean las que faltan.
                    </p>
                    <button
                        type="button"
                        disabled={busy || !isEventActive}
                        onClick={() => request(`/api/events/${event.id}/bracelets/personalized`, {}, 'No se pudieron generar las pulseras.')}
                        className={`${primaryButton} w-full`}
                    >
                        <UserCheck className="w-4 h-4" /> Generar para confirmados
                    </button>
                </div>

                {batches.length > 0 && (
                    <div className={`${cardClass} space-y-3`}>
                        <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">Lotes</h3>
                        <ul className="space-y-2">
                            {batches.map(batch => (
                                <li key={batch.batch} className="flex items-center justify-between gap-3 px-3 py-2.5 rounded-xl border border-stone-200 dark:border-zinc-800">
                                    <span className="min-w-0">
                                        <span className="block text-xs font-semibold text-stone-900 dark:text-stone-100 truncate">{batch.batch}</span>
                                        <span className="block text-[11px] text-stone-500">
                                            {batch.kind === 'personalized' ? 'Nominal' : 'En blanco'} · {batch.total} ({batch.assigned} entregadas, {batch.available} libres{batch.revoked ? `, ${batch.revoked} anuladas` : ''})
                                        </span>
                                    </span>
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => request(`/api/events/${event.id}/bracelets/print`, { batch: batch.batch }, 'No se pudo preparar la reimpresión.')}
                                        className={secondaryButton}
                                    >
                                        <Printer className="w-4 h-4" /> Reimprimir
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>

            <div className={`${cardClass} xl:col-span-3 space-y-4`}>
                <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">Diseño e impresión</h3>
                {!doc ? (
                    <p className="text-xs text-stone-500 dark:text-zinc-400 py-10 text-center">Generá un lote o elegí uno para reimprimir y vas a ver acá la vista previa.</p>
                ) : (
                    <>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Color</label>
                                <select value={options.themeId} onChange={(e) => setOptions({ ...options, themeId: e.target.value })} className={inputClass}>
                                    {BRACELET_THEMES.map(theme => <option key={theme.id} value={theme.id}>{theme.name}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Título</label>
                                <input maxLength={40} value={options.title} onChange={(e) => setOptions({ ...options, title: e.target.value })} className={inputClass} placeholder={doc.event.title} />
                            </div>
                            <div>
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Etiqueta (opcional)</label>
                                <input maxLength={24} value={options.label} onChange={(e) => setOptions({ ...options, label: e.target.value })} className={inputClass} placeholder="Ej. VIP · Familia" />
                            </div>
                            <div>
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Texto del extremo</label>
                                <input maxLength={40} value={options.footer} onChange={(e) => setOptions({ ...options, footer: e.target.value })} className={inputClass} placeholder="Pulsera personal e intransferible" />
                            </div>
                        </div>
                        <label className="inline-flex items-center gap-2 text-xs font-semibold text-stone-700 dark:text-zinc-300 cursor-pointer">
                            <input type="checkbox" checked={options.showTable} onChange={(e) => setOptions({ ...options, showTable: e.target.checked })} />
                            Mostrar la mesa en las pulseras nominales
                        </label>
                        <div className="rounded-2xl border border-stone-200 dark:border-zinc-800 overflow-hidden bg-stone-100">
                            <iframe title="Vista previa de pulseras" srcDoc={html} className="w-full h-[420px] bg-white" />
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <button type="button" onClick={() => printHtml(html)} className={primaryButton}>
                                <Printer className="w-4 h-4" /> Imprimir {doc.items.length} pulseras
                            </button>
                            <button type="button" onClick={() => downloadBraceletsCsv(doc)} className={secondaryButton}>
                                <Download className="w-4 h-4" /> CSV para imprenta
                            </button>
                        </div>
                        <p className="text-[11px] text-stone-500 leading-relaxed">
                            A4 horizontal, 7 tiras por hoja (278 × 26 mm), escala 100%. Usá papel grueso o sintético y cierre adhesivo en el extremo
                            “Pegar aquí”. El CSV y las hojas tienen los códigos completos: compartilos solo con la imprenta.
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}

function BraceletList({ bracelets, isEventActive, toast, onChanged }) {
    const [status, setStatus] = useState('');
    const [search, setSearch] = useState('');
    const [confirm, setConfirm] = useState(null); // { bracelet, action: 'unlink' | 'revoke' }
    const [busy, setBusy] = useState(false);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();
        return bracelets.filter(b => (!status || b.status === status) && (!term
            || b.last4.toLowerCase().includes(term)
            || (b.person_name || '').toLowerCase().includes(term)
            || (b.batch || '').toLowerCase().includes(term)));
    }, [bracelets, status, search]);

    const run = async () => {
        const { bracelet, action } = confirm;
        setBusy(true);
        const { ok, json } = await apiFetch(`/api/bracelets/${bracelet.id}/${action}`, {
            method: 'POST',
            body: JSON.stringify(action === 'revoke' ? { reason: 'Perdida o dañada' } : {}),
        });
        setBusy(false);
        setConfirm(null);
        toast(errorOf(json, ok ? '' : 'No se pudo completar la acción.'));
        if (ok) onChanged();
    };

    return (
        <div className={`${cardClass} space-y-4`}>
            <div className="flex flex-col sm:flex-row gap-3">
                <div className="relative flex-1">
                    <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                    <input value={search} onChange={(e) => setSearch(e.target.value)} className={`${inputClass} pl-9`} placeholder="Nombre, lote o últimos 4 caracteres" />
                </div>
                <select value={status} onChange={(e) => setStatus(e.target.value)} className={`${inputClass} sm:w-48`}>
                    <option value="">Todos los estados</option>
                    {Object.entries(STATUS_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
            </div>

            <div className="overflow-x-auto">
                <table className="w-full text-xs">
                    <thead>
                        <tr className="text-left text-[10px] uppercase tracking-[0.12em] text-stone-500 border-b border-stone-200 dark:border-zinc-800">
                            <th className="py-2 pr-3">Pulsera</th>
                            <th className="py-2 pr-3">Persona</th>
                            <th className="py-2 pr-3">Mesa</th>
                            <th className="py-2 pr-3">Estado</th>
                            <th className="py-2 pr-3">Ingreso</th>
                            <th className="py-2" />
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-stone-100 dark:divide-zinc-800">
                        {filtered.map(b => (
                            <tr key={b.id} className="text-stone-800 dark:text-zinc-200">
                                <td className="py-2.5 pr-3">
                                    <span className="font-mono font-bold">••••{b.last4}</span>
                                    <span className="block text-[10px] text-stone-500">{b.batch}</span>
                                </td>
                                <td className="py-2.5 pr-3">{b.person_name || '—'}</td>
                                <td className="py-2.5 pr-3">{b.table_number || '—'}</td>
                                <td className="py-2.5 pr-3">
                                    <span className={`px-2 py-0.5 rounded-full text-[10px] font-bold ${b.status === 'assigned' ? 'bg-emerald-100 text-emerald-700' : b.status === 'revoked' ? 'bg-rose-100 text-rose-700' : 'bg-stone-100 text-stone-600'}`}>
                                        {STATUS_LABELS[b.status]}
                                    </span>
                                    {b.revoked_reason && <span className="block text-[10px] text-stone-500 mt-0.5">{b.revoked_reason}</span>}
                                </td>
                                <td className="py-2.5 pr-3">{b.checked_in_at ? `${b.checked_in_at} hs` : '—'}</td>
                                <td className="py-2.5 text-right whitespace-nowrap">
                                    {b.status === 'assigned' && (
                                        <button type="button" disabled={!isEventActive} onClick={() => setConfirm({ bracelet: b, action: 'unlink' })} className="p-2 rounded-lg text-stone-500 hover:bg-stone-100 dark:hover:bg-zinc-800 cursor-pointer" title="Desvincular (se entregó a otra persona)">
                                            <Undo2 className="w-4 h-4" />
                                        </button>
                                    )}
                                    {b.status !== 'revoked' && (
                                        <button type="button" disabled={!isEventActive} onClick={() => setConfirm({ bracelet: b, action: 'revoke' })} className="p-2 rounded-lg text-rose-500 hover:bg-rose-50 dark:hover:bg-rose-950/30 cursor-pointer" title="Anular (perdida o dañada)">
                                            <Ban className="w-4 h-4" />
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {filtered.length === 0 && (
                            <tr><td colSpan={6} className="py-8 text-center text-stone-500">No hay pulseras con ese filtro.</td></tr>
                        )}
                    </tbody>
                </table>
            </div>

            <ConfirmModal
                isOpen={Boolean(confirm)}
                onClose={() => setConfirm(null)}
                onConfirm={run}
                loading={busy}
                variant={confirm?.action === 'revoke' ? 'danger' : 'warning'}
                title={confirm?.action === 'revoke' ? `¿Anular la pulsera ••••${confirm?.bracelet.last4}?` : `¿Desvincular la pulsera ••••${confirm?.bracelet.last4}?`}
                message={confirm?.action === 'revoke'
                    ? 'Dejará de ser válida para siempre. Usalo si se perdió o se dañó, y entregá otra desde la puerta.'
                    : 'Vuelve a quedar disponible para entregarla a otra persona. El ingreso ya registrado no se deshace.'}
                confirmText={confirm?.action === 'revoke' ? 'Anular' : 'Desvincular'}
            />
        </div>
    );
}
