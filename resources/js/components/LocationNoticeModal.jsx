import React, { useEffect, useState } from 'react';
import { MapPin, X, Users, Clock, Check, AlertCircle } from 'lucide-react';
import GoogleLocationPicker from './GoogleLocationPicker';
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

function tagFor(guest) {
    if (guest.channel !== 'cloud') return { tag: 'Bot', tagClass: 'bg-zinc-100 text-zinc-600' };
    return { tag: guest.inside_template ? 'Oficial · plantilla' : 'Oficial · texto', tagClass: 'bg-emerald-100 text-emerald-700' };
}

/**
 * The location sent in the invitation was wrong: change it (admin only) and tell the guests, each group on its
 * own and with its own text. The text is reviewed and edited in SendReviewModal (onReview).
 */
export default function LocationNoticeModal({ open, event, canEdit, onClose, onEventUpdated, onReview, onQueued, showToast }) {
    const [location, setLocation] = useState('');
    const [info, setInfo] = useState(null);
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);
    const [queued, setQueued] = useState({}); // groups sent from this window, until the location changes
    const [oldInText, setOldInText] = useState(false);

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

    const review = (group) => {
        const list = info.guests.filter((g) => g.group === group && !g.told);
        const template = info.templates[group];
        const viaTemplate = list.some((g) => g.inside_template);
        onReview({
            title: `Avisar ubicación a ${GROUPS[group].label.toLowerCase()} (${list.length})`,
            description: `Nueva ubicación: ${info.location}. Podés editar el texto y destildar a quien no quieras avisar. Salen de a uno, con pausas y respetando el límite diario.`,
            confirmLabel: 'Enviar ubicación',
            items: list.map((g) => ({ id: g.id, name: g.name, phone: g.phone, ...tagFor(g), preview: renderFor(g, template, info) })),
            editor: {
                defaultText: template,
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
            <div role="dialog" aria-label="Corregir ubicación" className="bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 rounded-3xl w-full max-w-xl max-h-[90vh] flex flex-col shadow-2xl overflow-hidden">
                <div className="p-5 border-b border-zinc-100 dark:border-zinc-800 flex items-start justify-between gap-4">
                    <div>
                        <h2 className="text-lg font-bold text-zinc-900 dark:text-white flex items-center gap-2"><MapPin className="w-5 h-5 text-rose-500" /> Corregir ubicación</h2>
                        <p className="text-xs text-zinc-500 dark:text-zinc-400 mt-1">Cambiá la ubicación y avisá por WhatsApp a los que ya la recibieron.</p>
                    </div>
                    <button type="button" onClick={onClose} aria-label="Cerrar" className="p-2 rounded-xl text-zinc-400 hover:bg-zinc-100 dark:hover:bg-zinc-800"><X className="w-5 h-5" /></button>
                </div>

                <div className="p-5 space-y-5 overflow-y-auto">
                    <section className="space-y-3">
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

                    <section className="space-y-2">
                        <div className="text-[11px] font-black uppercase tracking-wider text-zinc-400">Avisar por WhatsApp</div>
                        {dirty && <p className="text-[11px] font-semibold text-amber-700 dark:text-amber-400">Guardá la ubicación nueva antes de avisar.</p>}
                        {error && <p className="text-xs font-semibold text-red-600 dark:text-red-400">{error}</p>}
                        {!info && !error && <p className="text-xs text-zinc-500">Cargando invitados...</p>}
                        {info && Object.entries(GROUPS).map(([key, g]) => {
                            const all = info.guests.filter((x) => x.group === key);
                            const told = all.filter((x) => x.told).length;
                            const left = all.length - told;
                            const Icon = g.icon;
                            return (
                                <div key={key} className={`rounded-2xl border p-3 flex items-center justify-between gap-3 ${g.tone}`}>
                                    <div className="min-w-0">
                                        <div className="text-xs font-bold flex items-center gap-1.5"><Icon className="w-3.5 h-3.5" /> {g.label} ({all.length})</div>
                                        <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-0.5">{g.help}{told > 0 ? ` Ya avisados: ${told}.` : ''}</p>
                                    </div>
                                    {queued[key] ? (
                                        <span className="shrink-0 flex items-center gap-1 text-[11px] font-bold"><Check className="w-3.5 h-3.5" /> {queued[key]} en camino</span>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => review(key)}
                                            disabled={dirty || saving || left === 0 || !info.location}
                                            className="shrink-0 px-3 py-2 rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-bold disabled:opacity-40"
                                        >
                                            Revisar y avisar ({left})
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                        <p className="text-[11px] text-zinc-500 dark:text-zinc-400">No se avisa a los que rechazaron ni a los que todavía no recibieron la invitación: a ellos les va a llegar con la ubicación nueva.</p>
                    </section>
                </div>
            </div>
        </div>
    );
}
