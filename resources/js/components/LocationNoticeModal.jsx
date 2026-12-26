import React, { useEffect, useRef, useState } from 'react';
import { MapPin, X, Users, Clock, Check, AlertCircle, RotateCcw } from 'lucide-react';
import GoogleLocationPicker from './GoogleLocationPicker';
import { findBadBraces } from './SendReviewModal';
import { apiFetch } from '../api';

const PLACEHOLDERS = [
    { key: 'nombre', label: 'Nombre' },
    { key: 'pareja', label: 'Anfitriones' },
    { key: 'lugar', label: 'Ubicación' },
    { key: 'link', label: 'Link invitación' },
    { key: 'lugares', label: 'Lugares reservados' },
    { key: 'fecha_limite', label: 'Fecha límite' },
];

const GROUPS = {
    confirmed: {
        label: 'Confirmados',
        icon: Users,
        help: 'Ya dijeron que van. Se les aclara que su confirmación sigue igual.',
        tone: 'border-emerald-200 dark:border-emerald-800/60 text-emerald-700 dark:text-emerald-300',
    },
    pending: {
        label: 'Pendientes',
        icon: Clock,
        help: 'Recibieron la invitación y no respondieron. Se les recuerda que pueden confirmar.',
        tone: 'border-amber-200 dark:border-amber-800/60 text-amber-700 dark:text-amber-300',
    },
};

/**
 * What a guest receives, as the server sends it (LocationNotice::render): placeholders filled, the automatic
 * chat signature and, through the official number outside the 24 h window, inside Meta's "notice" template
 * (one paragraph, without our own greeting, 1000 characters at most).
 */
function renderFor(guest, template, info) {
    let text = template.trim();
    if (guest.inside_template) text = text.replace(/^\s*¡?\s*hola[^!\n]*!\s*(?:👋\s*)?/iu, '');
    text = Object.entries(guest.vars || {}).reduce((t, [k, v]) => t.split(`{${k}}`).join(v), text);
    if (info.signature && !/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/iu.test(text)) text += `\n\n${info.signature}`;
    if (!guest.inside_template) return text;
    const oneLine = Array.from(text.trim().replace(/\s*[\r\n\t]+\s*/g, ' · ').replace(/ {2,}/g, ' ')).slice(0, 1000).join('');
    return info.notice_text
        ? info.notice_text.split('{{nombre}}').join(guest.first_name).split('{{mensaje}}').join(oneLine)
        : oneLine;
}

// The guest with the address being typed (not saved yet), as WhatsAppMessage::placeholders builds it
function withLocation(guest, location) {
    const link = (guest.channel === 'cloud' || (guest.vars?.lugar || '').includes('maps.google.com')) && !location.startsWith('http');
    const query = encodeURIComponent(location).replace(/%20/g, '+');
    const lugar = !location ? 'Por confirmar' : link ? `${location}\n🗺️ Ver en Google Maps: https://maps.google.com/?q=${query}` : location;
    return { ...guest, vars: { ...guest.vars, lugar } };
}

function tagFor(guest) {
    if (guest.channel !== 'cloud') return { tag: 'Bot', tagClass: 'bg-zinc-100 text-zinc-600' };
    return { tag: guest.inside_template ? 'Oficial · plantilla' : 'Oficial · texto', tagClass: 'bg-emerald-100 text-emerald-700' };
}

/**
 * The location sent in the invitation was wrong: change it (admin only) and tell the guests, each group on its
 * own and with its own text, edited here with its preview. Who gets it is chosen in SendReviewModal (onReview).
 */
export default function LocationNoticeModal({ open, event, canEdit, onClose, onEventUpdated, onReview, onQueued, showToast }) {
    const [location, setLocation] = useState('');
    const [info, setInfo] = useState(null);
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);
    const [queued, setQueued] = useState({}); // groups sent from this window, until the location changes
    const [oldInText, setOldInText] = useState(false);
    const [group, setGroup] = useState('confirmed');
    const [texts, setTexts] = useState({}); // edited text of each group (none = the original)
    const textRef = useRef(null);

    const eventId = event?.id;
    const saved = (event?.location || '').trim();
    const dirty = canEdit && location.trim() !== saved;

    const load = async () => {
        setError('');
        const { ok, json } = await apiFetch(`/api/events/${eventId}/location-notice`);
        if (ok && json) setInfo(json);
        else setError(json?.message || 'No se pudo cargar la lista de invitados a avisar.');
    };

    useEffect(() => {
        if (!open || !eventId) return;
        setLocation(event.location || '');
        setInfo(null);
        setQueued({});
        setOldInText(false);
        setGroup('confirmed');
        setTexts({});
        load();
    }, [open, eventId]);

    if (!open) return null;

    const save = async () => {
        const next = location.trim();
        if (!next) return;
        setSaving(true);
        setError('');
        const { ok, json } = await apiFetch(`/api/event/${eventId}`, { method: 'PUT', body: JSON.stringify({ location: next }) });
        if (ok && json?.event) {
            // The invitation text may have the old address typed by hand instead of {lugar}
            const old = saved.split(',')[0].trim().toLowerCase();
            const texts = `${event.message_template || ''}\n${event.message_template_single || ''}`.toLowerCase();
            setOldInText(old.length > 3 && old !== next.split(',')[0].trim().toLowerCase() && texts.includes(old));
            onEventUpdated(json.event);
            setLocation(json.event.location || '');
            setQueued({});
            showToast('Ubicación actualizada. Ahora podés avisar a los invitados.');
            await load();
        } else {
            setError(json?.message || 'No se pudo guardar la ubicación.');
        }
        setSaving(false);
    };

    const template = info?.templates?.[group] || '';
    const text = texts[group] ?? template;
    const edited = text !== template;
    const setText = (value) => setTexts((prev) => ({ ...prev, [group]: value ?? undefined }));
    const badBraces = findBadBraces(text, PLACEHOLDERS);
    const all = (info?.guests || []).filter((g) => g.group === group);
    const told = all.filter((g) => g.told).length;
    const left = all.length - told;
    const sample = all.find((g) => !g.told) || all[0];
    const shownLocation = canEdit ? location.trim() : saved;

    const insert = (key) => {
        const el = textRef.current;
        const start = el?.selectionStart ?? text.length;
        const end = el?.selectionEnd ?? start;
        const next = `${text.slice(0, start)}{${key}}${text.slice(end)}`;
        setText(next.slice(0, 1500));
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(start + key.length + 2, start + key.length + 2);
        });
    };

    const review = () => {
        const list = all.filter((g) => !g.told);
        const viaTemplate = list.some((g) => g.inside_template);
        onReview({
            title: `Avisar ubicación a ${GROUPS[group].label.toLowerCase()} (${list.length})`,
            description: `Nueva ubicación: ${info.location}. Podés editar el texto y destildar a quien no quieras avisar. Salen de a uno, con pausas y respetando el límite diario.`,
            confirmLabel: 'Enviar ubicación',
            items: list.map((g) => ({ id: g.id, name: g.name, phone: g.phone, ...tagFor(g), preview: renderFor(g, template, info) })),
            editor: {
                defaultText: template,
                initialText: edited ? text : null,
                placeholders: PLACEHOLDERS,
                hint: viaTemplate
                    ? 'A quienes tienen la etiqueta «Oficial · plantilla» les llega dentro del aviso aprobado por Meta: en un solo párrafo y con el saludo de la plantilla.'
                    : null,
                render: (item, text) => {
                    const guest = list.find((g) => g.id === item.id);
                    return guest ? renderFor(guest, text, info) : text;
                },
            },
            onConfirm: async (ids, text) => {
                const { ok, json } = await apiFetch(`/api/events/${eventId}/location-notice`, {
                    method: 'POST',
                    body: JSON.stringify({ group, guest_ids: ids, text, location: info.location }),
                });
                showToast(json?.message || 'No se pudo programar el aviso de ubicación.');
                // Not queued: the review stays open, with the edited text
                if (!ok) return;
                onReview(null);
                setQueued((prev) => ({ ...prev, [group]: ids.length }));
                onQueued();
            },
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-zinc-950/70 backdrop-blur-md animate-fade-in">
            <div role="dialog" aria-label="Corregir ubicación" className="bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 rounded-3xl w-full max-w-4xl max-h-[90vh] flex flex-col shadow-2xl overflow-hidden">
                <div className="p-5 border-b border-zinc-100 dark:border-zinc-800 flex items-start justify-between gap-4">
                    <div>
                        <h2 className="text-lg font-bold text-zinc-900 dark:text-white flex items-center gap-2"><MapPin className="w-5 h-5 text-rose-500" /> Corregir ubicación</h2>
                        <p className="text-xs text-zinc-500 dark:text-zinc-400 mt-1">Cambiá la ubicación, revisá el mensaje y avisá por WhatsApp a los que ya la recibieron.</p>
                    </div>
                    <button type="button" onClick={onClose} aria-label="Cerrar" className="p-2 rounded-xl text-zinc-400 hover:bg-zinc-100 dark:hover:bg-zinc-800"><X className="w-5 h-5" /></button>
                </div>

                <div className="p-5 grid md:grid-cols-2 gap-6 overflow-y-auto">
                    <section className="space-y-3 min-w-0">
                        <div className="text-xs text-zinc-600 dark:text-zinc-300">Ubicación actual: <strong className="text-zinc-900 dark:text-white">{saved || 'Sin cargar'}</strong></div>
                        {canEdit ? (
                            <>
                                <GoogleLocationPicker value={location} onChange={setLocation} />
                                <button
                                    type="button"
                                    onClick={save}
                                    disabled={!dirty || !location.trim() || saving}
                                    className="w-full px-4 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold disabled:opacity-50"
                                >
                                    {saving ? 'Guardando...' : 'Guardar ubicación'}
                                </button>
                            </>
                        ) : (
                            <p className="text-xs text-zinc-500 dark:text-zinc-400">La ubicación la cambia el administrador. Una vez corregida, podés avisar a los invitados desde acá.</p>
                        )}
                        {oldInText && (
                            <p className="flex gap-1.5 text-[11px] font-semibold text-amber-700 dark:text-amber-400"><AlertCircle className="w-4 h-4 shrink-0" /> El texto de la invitación tiene la ubicación anterior escrita a mano. Corregilo en Configurar Evento para las próximas invitaciones.</p>
                        )}
                        {event?.cover_photo_path && (
                            <p className="text-[11px] text-zinc-500 dark:text-zinc-400">Si la imagen de la invitación muestra la dirección, hay que reemplazarla aparte.</p>
                        )}
                    </section>

                    <section className="space-y-3 min-w-0">
                        <div className="text-[11px] font-black uppercase tracking-wider text-zinc-400">Mensaje de WhatsApp</div>
                        {error && <p className="text-xs font-semibold text-red-600 dark:text-red-400">{error}</p>}
                        {!info && !error && <p className="text-xs text-zinc-500">Cargando invitados...</p>}
                        {info && (
                            <>
                                <div role="tablist" className="grid grid-cols-2 gap-2">
                                    {Object.entries(GROUPS).map(([key, g]) => {
                                        const Icon = g.icon;
                                        return (
                                            <button
                                                key={key}
                                                type="button"
                                                role="tab"
                                                aria-selected={group === key}
                                                onClick={() => setGroup(key)}
                                                className={`rounded-xl border px-3 py-2 text-xs font-bold flex items-center justify-center gap-1.5 ${group === key ? `${g.tone} bg-zinc-50 dark:bg-zinc-800` : 'border-transparent text-zinc-500 hover:bg-zinc-50 dark:hover:bg-zinc-800'}`}
                                            >
                                                <Icon className="w-3.5 h-3.5" /> {g.label} ({info.guests.filter((x) => x.group === key).length})
                                            </button>
                                        );
                                    })}
                                </div>
                                <p className="text-[11px] text-zinc-500 dark:text-zinc-400">{GROUPS[group].help}{told > 0 ? ` Ya avisados: ${told}.` : ''}</p>

                                <div>
                                    <div className="flex items-center justify-between gap-2 mb-1">
                                        <label htmlFor="location-notice-text" className="text-xs font-bold text-zinc-700 dark:text-zinc-300">Texto para {GROUPS[group].label.toLowerCase()}</label>
                                        {edited && (
                                            <button type="button" onClick={() => setText(null)} className="flex items-center gap-1 text-[11px] font-bold text-zinc-500 hover:text-zinc-700 dark:hover:text-zinc-300">
                                                <RotateCcw className="w-3.5 h-3.5" /> Usar el original
                                            </button>
                                        )}
                                    </div>
                                    <textarea
                                        id="location-notice-text"
                                        ref={textRef}
                                        value={text}
                                        onChange={(e) => setText(e.target.value)}
                                        rows={8}
                                        maxLength={1500}
                                        className="w-full text-xs rounded-xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-900 dark:text-white p-2.5 outline-none focus:border-rose-400"
                                    />
                                    <div className="flex flex-wrap gap-1 mt-1">
                                        {PLACEHOLDERS.map((p) => (
                                            <button key={p.key} type="button" onClick={() => insert(p.key)} title={`Insertar {${p.key}}`} className="px-2 py-0.5 rounded-lg bg-zinc-100 dark:bg-zinc-800 text-[10px] font-semibold text-zinc-600 dark:text-zinc-300 hover:bg-rose-50 dark:hover:bg-rose-950/30">
                                                {p.label}
                                            </button>
                                        ))}
                                    </div>
                                    {badBraces && <p className="text-[11px] font-bold text-red-600 dark:text-red-400 mt-1.5">«{badBraces}» le llegaría al invitado con las llaves. Escribilo sin {'{ }'} o usá los botones de arriba.</p>}
                                    {!badBraces && text.trim() !== '' && !text.includes('{lugar}') && <p className="text-[11px] font-semibold text-amber-700 dark:text-amber-400 mt-1.5">El texto no usa el dato «Ubicación»: revisá que diga la dirección correcta.</p>}
                                </div>

                                <div>
                                    <div className="text-xs font-bold text-zinc-700 dark:text-zinc-300 mb-1">{sample ? `Así le llega a ${sample.first_name}` : 'Vista previa'}</div>
                                    <div className="rounded-2xl bg-[#e7ddd3] dark:bg-zinc-800 p-3 max-h-56 overflow-y-auto">
                                        <div data-testid="location-preview" className="max-w-[95%] ml-auto bg-[#d9fdd3] dark:bg-emerald-900/60 text-zinc-900 dark:text-white rounded-xl rounded-tr-sm p-3 text-xs whitespace-pre-line break-words shadow-sm">
                                            {sample ? renderFor(withLocation(sample, shownLocation), text, info) : 'No hay invitados en este grupo.'}
                                        </div>
                                    </div>
                                    {sample?.inside_template && <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1">Va dentro del aviso aprobado por Meta: en un solo párrafo y con el saludo de la plantilla.</p>}
                                </div>

                                {queued[group] ? (
                                    <p className="flex items-center justify-center gap-1 text-xs font-bold text-emerald-700 dark:text-emerald-400 py-2"><Check className="w-4 h-4" /> {queued[group]} en camino</p>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={review}
                                        disabled={dirty || saving || left === 0 || !info.location || Boolean(badBraces) || text.trim() === ''}
                                        className="w-full px-4 py-2.5 rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-bold disabled:opacity-40"
                                    >
                                        Elegir invitados y enviar ({left})
                                    </button>
                                )}
                                {dirty && <p className="text-[11px] font-semibold text-amber-700 dark:text-amber-400">Guardá la ubicación nueva antes de enviar.</p>}
                                <p className="text-[11px] text-zinc-500 dark:text-zinc-400">No se avisa a los que rechazaron ni a los que todavía no recibieron la invitación: a ellos les va a llegar con la ubicación nueva.</p>
                            </>
                        )}
                    </section>
                </div>
            </div>
        </div>
    );
}
