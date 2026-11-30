import React, { useState, useEffect } from 'react';
import {
    Sparkles, Music, Gift, Tv, Heart, Calendar, MapPin, Disc,
    CheckCircle2, MessageSquare, Send, Clock, ShieldCheck, Link2, HelpCircle, Camera, Star, Eye, ExternalLink
} from 'lucide-react';
import { apiFetch } from '../api';

// Benefits for the event, written for a planner who already uses WhatsApp confirmations
const BENEFITS = [
    {
        icon: Link2, color: 'text-emerald-500',
        title: 'Se suma a lo que ya usás',
        text: 'El link de la invitación va en el mismo mensaje de WhatsApp. El invitado confirma igual que hoy y además la abre desde su celular.',
    },
    {
        icon: HelpCircle, color: 'text-blue-500',
        title: 'Menos consultas repetidas',
        text: 'Ubicación con mapa, horario, dress code y datos para regalos en un solo lugar. Los invitados dejan de preguntarte lo mismo uno por uno.',
    },
    {
        icon: Calendar, color: 'text-rose-500',
        title: 'Invitados más comprometidos',
        text: 'La cuenta regresiva y una invitación con el estilo de los novios generan expectativa y ayudan a que confirmen a tiempo.',
    },
    {
        icon: Disc, color: 'text-teal-500',
        title: 'Una fiesta con la música que quieren',
        text: 'Los invitados piden sus canciones antes del evento y el DJ llega con la lista armada.',
    },
    {
        icon: Tv, color: 'text-pink-500',
        title: 'Un momento wow en el salón',
        text: 'Fotos, videos y dedicatorias de los invitados se proyectan en vivo en la pantalla gigante, con moderación antes de salir.',
    },
    {
        icon: Camera, color: 'text-amber-500',
        title: 'Recuerdos para los novios',
        text: 'Las fotos, videos y mensajes que suben los invitados quedan guardados como recuerdo de la fiesta.',
    },
];

const formatDate = (iso) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
    return m ? `${m[3]}/${m[2]}/${m[1]}` : 'Sábado 14/11';
};

/**
 * Shown instead of the Digital Invitation suite when the event doesn't have it:
 * a preview of what it offers and, for planners, a button to request it.
 */
export default function DigitalInvitationDemo({ event, user, showToast, onEnabled }) {
    const isAdmin = user?.role === 'admin';
    const [pendingRequest, setPendingRequest] = useState(null);
    const [notes, setNotes] = useState('');
    const [sending, setSending] = useState(false);
    const [directWhatsAppUrl, setDirectWhatsAppUrl] = useState(null);
    const [enabling, setEnabling] = useState(false);

    // Admin: enable the add-on right here (same as the checkbox in "Configurar Evento")
    const handleEnable = async () => {
        if (!window.confirm(`¿Habilitar la Invitación Digital para el evento de ${event.couple_names || event.title}? Hacelo cuando el cliente la haya contratado.`)) return;
        setEnabling(true);
        const { ok, json } = await apiFetch(`/api/event/${event.id}`, {
            method: 'PUT',
            body: JSON.stringify({ digital_invitation_addon: true }),
        });
        setEnabling(false);
        if (ok && json?.event) {
            if (showToast) showToast('Invitación Digital habilitada para este evento.');
            if (onEnabled) onEnabled(json.event);
        } else if (showToast) {
            showToast(json?.message || 'No se pudo habilitar la Invitación Digital.');
        }
    };

    useEffect(() => {
        if (!isAdmin) fetchPendingRequest();
    }, [event.id]);

    const fetchPendingRequest = async () => {
        try {
            const { ok, json } = await apiFetch('/api/plan-requests');
            if (ok && Array.isArray(json?.requests)) {
                setPendingRequest(json.requests.find(r =>
                    r.event_id === event.id && r.type === 'digital_invitation' && r.status === 'pending'
                ) || null);
            }
        } catch (err) {
            console.error(err);
        }
    };

    const handleRequest = async () => {
        setSending(true);
        try {
            const { ok, json } = await apiFetch(`/api/events/${event.id}/digital-invitation-request`, {
                method: 'POST',
                body: JSON.stringify({ notes: notes.trim() || null })
            });
            if (ok && json?.request) {
                setPendingRequest(json.request);
                if (json.whatsapp_notified === false && json.direct_whatsapp_url) {
                    setDirectWhatsAppUrl(json.direct_whatsapp_url);
                }
                if (showToast) showToast(json.message);
            } else if (showToast) {
                showToast(json?.message || 'No se pudo enviar la solicitud.');
            }
        } catch (err) {
            console.error(err);
        } finally {
            setSending(false);
        }
    };

    const hosts = event.couple_names || event.title || 'Sofía & Mateo';
    const isEventActive = event.is_active !== false;

    // The demo invitation is personalized with this event's names, date and place
    const demoUrl = (() => {
        const params = new URLSearchParams({ n: hosts });
        const date = /^\d{4}-\d{2}-\d{2}/.exec(event.event_date || '');
        if (date) params.set('f', date[0]);
        if (event.location) params.set('l', event.location);
        return `/demo/invitacion?${params.toString()}`;
    })();

    return (
        <div className="space-y-6 font-sans animate-fade-in">
            {/* Editorial Atelier Header */}
            <div className="relative p-6 sm:p-8 rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden space-y-4">
                <div className="pointer-events-none absolute -top-24 -left-24 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-24 right-0 w-72 h-72 rounded-full bg-amber-400/10 blur-3xl" />
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="relative z-10 space-y-3">
                    <div className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-emerald-500/15 border border-emerald-400/30 text-emerald-300 text-[10px] font-semibold tracking-[0.18em] uppercase">
                        <CheckCircle2 className="w-3.5 h-3.5" /> Ya confirmás invitados por WhatsApp
                    </div>
                    <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight leading-snug">
                        Llevá el evento de <span className="text-white">{hosts}</span> al siguiente nivel con la{' '}
                        <span className="text-transparent bg-clip-text bg-gradient-to-r from-[#F5D7A1] via-amber-200 to-rose-300">Invitación Digital</span>
                    </h2>
                    <p className="text-xs sm:text-sm text-stone-300/85 max-w-2xl leading-relaxed">
                        Podés sumarla a este evento sin cambiar nada de cómo trabajás hoy: las confirmaciones siguen llegando por WhatsApp,
                        y los invitados además reciben una invitación que los entusiasma, les responde todas sus dudas y los hace parte de la fiesta.
                    </p>
                    <div className="pt-1">
                        <a
                            href={demoUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 text-[#1B1015] text-xs font-bold shadow-lg shadow-black/30 transition-all active:scale-[0.98]"
                        >
                            <Eye className="w-4 h-4" /> Ver invitación de demo con los datos de este evento
                            <ExternalLink className="w-3.5 h-3.5" />
                        </a>
                    </div>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-5 gap-6 items-start">
                {/* Phone preview (demo) */}
                <div className="lg:col-span-2 flex justify-center">
                    <div className="relative w-full max-w-[295px] rounded-[2.5rem] border-[10px] border-[#1D1518] dark:border-zinc-700 bg-[#140D10] shadow-2xl overflow-hidden" aria-label="Vista previa de ejemplo">
                        <div className="absolute top-3 left-3 z-10 px-2.5 py-0.5 rounded-full bg-black/55 backdrop-blur-sm border border-amber-200/25 text-[9px] font-bold uppercase tracking-widest text-amber-200">Demo</div>
                        <div className="h-44 bg-gradient-to-br from-[#4A2230] via-[#7A3548] to-[#C88A5B] flex flex-col items-center justify-center text-center px-5 relative">
                            <div className="pointer-events-none absolute inset-2 rounded-2xl border border-amber-100/20" />
                            <Heart className="w-5 h-5 text-amber-200 mb-1.5" />
                            <div className="text-[9px] uppercase tracking-[0.3em] text-amber-100/85">Nos casamos</div>
                            <div className="font-serif-luxury text-2xl font-semibold text-white leading-tight mt-1">{hosts}</div>
                        </div>
                        <div className="p-4 space-y-3 bg-[#FFFDFB] dark:bg-[#141012]">
                            <div className="grid grid-cols-4 gap-1.5 text-center">
                                {[['24', 'días'], ['08', 'hs'], ['35', 'min'], ['12', 'seg']].map(([n, l]) => (
                                    <div key={l} className="rounded-xl bg-stone-100/80 dark:bg-zinc-900 border border-stone-200/70 dark:border-zinc-800 py-1.5">
                                        <div className="font-serif-luxury text-sm font-semibold text-rose-700 dark:text-amber-300">{n}</div>
                                        <div className="text-[9px] text-stone-500 dark:text-zinc-400">{l}</div>
                                    </div>
                                ))}
                            </div>
                            <div className="space-y-1.5 text-[11px] text-stone-600 dark:text-zinc-300">
                                <div className="flex items-center gap-1.5"><Calendar className="w-3.5 h-3.5 text-rose-500 shrink-0" /> {formatDate(event.event_date)}</div>
                                <div className="flex items-center gap-1.5"><MapPin className="w-3.5 h-3.5 text-rose-500 shrink-0" /> <span className="truncate">{event.location || 'Salón de Eventos'}</span></div>
                            </div>
                            <div className="flex items-center gap-2 p-2.5 rounded-xl bg-emerald-50/80 dark:bg-emerald-950/40 border border-emerald-200/60 dark:border-emerald-900/40 text-[10px] font-semibold text-emerald-700 dark:text-emerald-300">
                                <Music className="w-3.5 h-3.5 shrink-0" /> Sonando: “Nuestra canción”
                            </div>
                            <div className="flex items-center gap-2 p-2.5 rounded-xl bg-amber-50/80 dark:bg-amber-950/40 border border-amber-200/60 dark:border-amber-900/40 text-[10px] font-semibold text-amber-800 dark:text-amber-300">
                                <Gift className="w-3.5 h-3.5 shrink-0" /> Alias: boda.sofia.mateo <span className="ml-auto underline">Copiar</span>
                            </div>
                            <a
                                href={demoUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="w-full py-2.5 rounded-xl bg-gradient-to-r from-[#2B1820] to-[#4A2230] hover:brightness-110 text-amber-100 text-xs font-semibold flex items-center justify-center gap-1.5 transition-all shadow-sm"
                            >
                                <Eye className="w-3.5 h-3.5" /> Abrir demo interactiva
                            </a>
                        </div>
                    </div>
                </div>

                {/* Benefits + call to action */}
                <div className="lg:col-span-3 space-y-5">
                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 flex items-center gap-2">
                        <Star className="w-4 h-4 text-amber-500" /> Cómo eleva tu evento
                    </h3>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        {BENEFITS.map(({ icon: Icon, color, title, text }) => (
                            <div key={title} className="p-4 rounded-2xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800 shadow-sm flex gap-3 hover:border-stone-300 dark:hover:border-zinc-700 transition-colors">
                                <div className="w-9 h-9 rounded-xl bg-stone-100 dark:bg-zinc-900 border border-stone-200/70 dark:border-zinc-800 flex items-center justify-center shrink-0">
                                    <Icon className={`w-4 h-4 ${color}`} />
                                </div>
                                <div>
                                    <div className="text-xs font-bold text-stone-900 dark:text-white">{title}</div>
                                    <div className="text-[11px] text-stone-500 dark:text-zinc-400 leading-relaxed mt-0.5">{text}</div>
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="p-5 sm:p-6 rounded-3xl bg-gradient-to-br from-[#FFFBF4] via-rose-50/40 to-amber-50/60 dark:from-[#1B1316] dark:via-[#161013] dark:to-[#1A1510] border border-amber-200/70 dark:border-amber-900/40 shadow-sm space-y-3.5">
                        {isAdmin ? (
                            <div className="space-y-3">
                                <div className="flex items-start gap-3 text-xs text-amber-950 dark:text-amber-200 leading-relaxed">
                                    <ShieldCheck className="w-5 h-5 text-amber-500 shrink-0" />
                                    <span>
                                        Estás viendo lo mismo que ve la planner: este evento <strong>no tiene la Invitación Digital</strong>,
                                        porque ningún plan la incluye y se habilita por evento cuando el cliente la contrata.
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    onClick={handleEnable}
                                    disabled={enabling || !isEventActive}
                                    className="w-full sm:w-auto px-6 py-3 rounded-xl bg-gradient-to-r from-amber-500 to-rose-500 hover:from-amber-600 hover:to-rose-600 text-white text-xs font-bold shadow-lg transition-all flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                                >
                                    <Sparkles className="w-4 h-4" />
                                    <span>{enabling ? 'Habilitando...' : 'Habilitar Invitación Digital en este evento'}</span>
                                </button>
                            </div>
                        ) : pendingRequest ? (
                            <div className="space-y-2">
                                <div className="flex items-start gap-3 text-xs text-amber-950 dark:text-amber-200 leading-relaxed">
                                    <Clock className="w-5 h-5 text-amber-500 shrink-0" />
                                    <span>
                                        <strong>Solicitud enviada</strong> el {new Date(pendingRequest.created_at).toLocaleDateString()}.
                                        La administración te va a contactar para habilitar la Invitación Digital en este evento.
                                    </span>
                                </div>
                                {directWhatsAppUrl && (
                                    <a
                                        href={directWhatsAppUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-700 dark:text-emerald-400 hover:underline"
                                    >
                                        <MessageSquare className="w-4 h-4" /> Avisar también por WhatsApp
                                    </a>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="font-serif-luxury text-base font-semibold text-stone-900 dark:text-white flex items-center gap-2">
                                    <Sparkles className="w-4 h-4 text-amber-500" /> ¿Querés sumarla al evento de {hosts}?
                                </div>
                                <p className="text-xs text-stone-600 dark:text-zinc-300 leading-relaxed">
                                    Envianos la solicitud y te contactamos con el costo. Una vez habilitada, la configurás vos misma desde esta sección,
                                    con el estilo, la música y los datos que quieran los novios.
                                </p>
                                <textarea
                                    rows={2}
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    maxLength={1000}
                                    disabled={!isEventActive}
                                    placeholder={isEventActive ? 'Mensaje opcional para la administración (ej: los novios quieren estilo rústico)' : 'Este evento ya finalizó'}
                                    className="w-full text-xs rounded-xl border border-stone-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-stone-900 dark:text-white p-3 focus:ring-2 focus:ring-amber-500/40 focus:border-amber-500 outline-none disabled:opacity-60"
                                />
                                <button
                                    type="button"
                                    onClick={handleRequest}
                                    disabled={sending || !isEventActive}
                                    className="w-full sm:w-auto px-6 py-3 rounded-xl bg-gradient-to-r from-[#2B1820] via-[#4A2230] to-rose-700 hover:brightness-110 text-amber-100 text-xs font-bold shadow-md transition-all flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                                >
                                    <Send className="w-4 h-4" />
                                    <span>{sending ? 'Enviando...' : 'Solicitar Invitación Digital'}</span>
                                </button>
                                <p className="text-[10px] text-stone-500 dark:text-zinc-400">
                                    Servicio adicional, independiente del plan. Tus confirmaciones por WhatsApp siguen funcionando igual.
                                </p>
                            </>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
