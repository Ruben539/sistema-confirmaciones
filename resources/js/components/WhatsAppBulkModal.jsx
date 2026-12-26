import React, { useState, useRef, useEffect } from 'react';
import { MessageSquare, ExternalLink, Copy, Check, X, Filter, Send, Sparkles, CheckCircle2, Play, Square, ShieldAlert, Clock, Pause, AlertCircle, Search, ChevronDown, ChevronUp, Users } from 'lucide-react';
import ConfirmModal from './ConfirmModal';
import { apiFetch } from '../api';
import { asksAttendance, externalFirstMessage, missingData, usesExternalInvitation } from '../externalInvitation';
import { filterConditionalTags, adaptSinglePluralPhrases } from '../guestSheet';

export default function WhatsAppBulkModal({ isOpen, onClose, event, guests, onMarkSent, bulkProgress, onBulkChanged }) {
    const [copiedId, setCopiedId] = useState(null);
    const [sentStatusFilter, setSentStatusFilter] = useState('not_sent'); // 'not_sent', 'all', 'sent'
    const [searchQuery, setSearchQuery] = useState('');
    const [expandedGuestId, setExpandedGuestId] = useState(null);
    const [sendingAutoId, setSendingAutoId] = useState(null);
    const [errorMessage, setErrorMessage] = useState(null);
    const [confirmModal, setConfirmModal] = useState({ isOpen: false, title: '', message: '', onConfirm: null, variant: 'info', confirmText: 'Confirmar' });

    // Live Bulk Sending State (runs in real time in the browser tab)
    const [isLiveSending, setIsLiveSending] = useState(false);
    const [isLivePaused, setIsLivePaused] = useState(false);
    const [delaySeconds, setDelaySeconds] = useState(15);
    const [currentSendingId, setCurrentSendingId] = useState(null);
    const [liveProgress, setLiveProgress] = useState({
        current: 0,
        total: 0,
        currentName: '',
        status: 'idle', // 'idle' | 'sending' | 'waiting' | 'paused' | 'done'
        countdown: 0
    });
    const [liveStats, setLiveStats] = useState({ success: 0, failed: 0 });
    const [guestErrors, setGuestErrors] = useState({});

    // Legacy server background queue state
    const [bulkQueued, setBulkQueued] = useState(null);

    const isStoppingRef = useRef(false);
    const isPausedRef = useRef(false);

    useEffect(() => {
        isPausedRef.current = isLivePaused;
    }, [isLivePaused]);

    if (!isOpen) return null;

    const pendingGuestsCount = guests.filter(g => g.whatsapp_status === 'not_sent').length;
    const sentGuestsCount = guests.filter(g => g.whatsapp_status === 'sent').length;

    const filteredGuests = guests.filter(g => {
        if (sentStatusFilter === 'not_sent' && g.whatsapp_status !== 'not_sent') return false;
        if (sentStatusFilter === 'sent' && g.whatsapp_status !== 'sent') return false;
        const term = searchQuery.trim().toLowerCase();
        if (term) {
            const nameMatch = (g.name || '').toLowerCase().includes(term);
            const phoneMatch = (g.phone || '').toLowerCase().includes(term);
            if (!nameMatch && !phoneMatch) return false;
        }
        return true;
    });

    const formatLocation = (loc) => {
        if (!loc || loc === 'Por confirmar') return 'Por confirmar';
        if (loc.startsWith('http://') || loc.startsWith('https://')) return loc;
        const mapsUrl = `https://maps.google.com/?q=${encodeURIComponent(loc)}`;
        return `${loc}\n🗺️ Ver en Google Maps: ${mapsUrl}`;
    };

    const formatMessage = (guest) => {
        const places = Math.max(1, guest.passes || 1);
        const isSingle = places === 1;
        if (usesExternalInvitation(event)) {
            return externalFirstMessage({
                text: event.external_invitation_text,
                url: event.external_invitation_url,
                missing: missingData(event, guest),
                confirmed: guest.status === 'confirmed' || !asksAttendance(event.rsvp_fields),
                values: {
                    nombre: guest.name,
                    pareja: event.couple_names || event.title,
                    lugar: formatLocation(event.location),
                    lugares: isSingle ? '1 persona' : `${places} personas`,
                    fecha_limite: 'la fecha indicada',
                },
            });
        }
        const isDigital = Boolean(event?.has_digital_invitation);
        let template = isSingle && event?.message_template_single
            ? event.message_template_single
            : (event?.message_template || (isDigital
                ? "¡Hola {nombre}! Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\n💌 Ver tu invitación y confirmar: {link}"
                : "¡Hola {nombre}! Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\nRespondé directamente a este mensaje:\n1️⃣ 1 - Confirmar Asistencia\n2️⃣ 2 - No podré asistir"));

        template = filterConditionalTags(template, places);
        if (isSingle && !event?.message_template_single) {
            template = adaptSinglePluralPhrases(template, 1);
        }
        if (isDigital) {
            template = template
                .replace(/\n*\s*respond[eé][^\n]*\n+\s*(?:1️⃣|\*?1\*?)[^\n]*\n+\s*(?:2️⃣|\*?2\*?)[^\n]*/gi, '')
                .replace(/\n{3,}/g, '\n\n')
                .trim();
        }

        const rsvpUrl = `${window.location.origin}/confirmar/${guest.token}`;
        const formattedLocation = formatLocation(event?.location);

        const placesText = places === 1 ? '1 persona' : `${places} personas`;
        let text = template;
        if (places > 1 && !text.includes('{lugares}')) {
            const line = '🎟️ Lugares reservados: *{lugares}*';
            text = /^.*respond/im.test(text) ? text.replace(/^(.*respond)/im, `${line}\n\n$1`) : `${text}\n\n${line}`;
        }
        if (event?.has_digital_invitation && !text.includes('{link}')) {
            const linkLine = '💌 Ver tu invitación y confirmar: {link}';
            text = /^.*respond/im.test(text) ? text.replace(/^(.*respond)/im, `${linkLine}\n\n$1`) : `${text}\n\n${linkLine}`;
        }

        return text
            .replace(/\{nombre\}/g, guest.name)
            .replace(/\{pareja\}/g, event?.couple_names || event?.title || 'nosotros')
            .replace(/\{lugares\}/g, placesText)
            .replace(/\{lugar\}/g, formattedLocation)
            .replace(/\{link\}/g, rsvpUrl);
    };

    const getWhatsAppUrl = (guest) => {
        let cleanPhone = guest.phone.replace(/[^\d]/g, '');
        const text = encodeURIComponent(formatMessage(guest));
        return `https://api.whatsapp.com/send?phone=${cleanPhone}&text=${text}`;
    };

    const handleSendClick = (guest) => {
        if (guest.whatsapp_status === 'sent') return;
        const url = getWhatsAppUrl(guest);
        window.open(url, '_blank');
        onMarkSent(guest.id);
    };

    const handleCopyClick = (guest) => {
        const text = formatMessage(guest);
        navigator.clipboard.writeText(text);
        setCopiedId(guest.id);
        setTimeout(() => setCopiedId(null), 2000);
    };

    // Single send via Baileys API
    const handleAutoSend = async (guest) => {
        if (guest.whatsapp_status === 'sent') return;

        setSendingAutoId(guest.id);
        setErrorMessage(null);
        try {
            const { ok, json } = await apiFetch(`/api/guests/${guest.id}/send-auto`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ mode: 'invitation', skip_throttle: true })
            });
            if (ok) {
                onMarkSent(guest.id);
            } else {
                setErrorMessage(json?.message || 'No se pudo enviar el mensaje.');
            }
        } catch (err) {
            console.error(err);
            setErrorMessage('No se pudo conectar con el bot Baileys. Verificá que el servicio en el puerto 3001 esté activo.');
        } finally {
            setSendingAutoId(null);
        }
    };

    // START LIVE BULK SENDING LOOP
    const startLiveBulkSending = async () => {
        const pendingList = guests.filter(g => g.whatsapp_status === 'not_sent');
        if (pendingList.length === 0) {
            setErrorMessage('Todos los invitados ya tienen el mensaje enviado.');
            return;
        }

        // Clear any previous queued banner and errors
        setBulkQueued(null);
        setErrorMessage(null);
        setGuestErrors({});
        isStoppingRef.current = false;
        isPausedRef.current = false;
        setIsLiveSending(true);
        setIsLivePaused(false);
        setLiveStats({ success: 0, failed: 0 });

        const total = pendingList.length;

        for (let i = 0; i < total; i++) {
            if (isStoppingRef.current) break;

            // Handle user pause
            while (isPausedRef.current) {
                if (isStoppingRef.current) break;
                setLiveProgress(prev => ({ ...prev, status: 'paused' }));
                await new Promise(r => setTimeout(r, 500));
            }
            if (isStoppingRef.current) break;

            const guest = pendingList[i];
            setCurrentSendingId(guest.id);
            setLiveProgress({
                current: i + 1,
                total,
                currentName: guest.name,
                status: 'sending',
                countdown: 0
            });

            // Send to current guest
            try {
                const { ok, json } = await apiFetch(`/api/guests/${guest.id}/send-auto`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ mode: 'invitation', skip_throttle: true })
                });

                if (ok) {
                    onMarkSent(guest.id);
                    setLiveStats(prev => ({ ...prev, success: prev.success + 1 }));
                } else {
                    setLiveStats(prev => ({ ...prev, failed: prev.failed + 1 }));
                    setGuestErrors(prev => ({ ...prev, [guest.id]: json?.message || 'Error al enviar' }));
                }
            } catch (err) {
                setLiveStats(prev => ({ ...prev, failed: prev.failed + 1 }));
                setGuestErrors(prev => ({ ...prev, [guest.id]: 'Error de conexión con el bot' }));
            }

            setCurrentSendingId(null);

            // If not the last guest and not stopped, wait safe interval with countdown
            if (i < total - 1 && !isStoppingRef.current) {
                setLiveProgress(prev => ({ ...prev, status: 'waiting' }));

                for (let c = delaySeconds; c > 0; c--) {
                    if (isStoppingRef.current) break;
                    while (isPausedRef.current) {
                        if (isStoppingRef.current) break;
                        setLiveProgress(prev => ({ ...prev, status: 'paused' }));
                        await new Promise(r => setTimeout(r, 500));
                    }
                    setLiveProgress(prev => ({ ...prev, countdown: c, status: 'waiting' }));
                    await new Promise(r => setTimeout(r, 1000));
                }
            }
        }

        setIsLiveSending(false);
        setCurrentSendingId(null);
        setLiveProgress(prev => ({
            ...prev,
            status: isStoppingRef.current ? 'idle' : 'done',
            countdown: 0
        }));
    };

    const stopLiveBulkSending = () => {
        isStoppingRef.current = true;
        setIsLiveSending(false);
        setIsLivePaused(false);
        setCurrentSendingId(null);
        setLiveProgress(prev => ({ ...prev, status: 'idle', countdown: 0 }));
    };

    const togglePauseLive = () => {
        setIsLivePaused(prev => !prev);
    };

    // Bulk send in the background on the server: pauses, daily quota and sending window are applied there,
    // and it goes on with this window or the browser closed (progress: bulkProgress, polled by the panel)
    const startServerBulk = async () => {
        setErrorMessage(null);
        const { ok, json } = await apiFetch(`/api/events/${event.id}/send-bulk-queue`, {
            method: 'POST',
            body: JSON.stringify({ mode: 'invitation' }),
        });
        if (ok) {
            setBulkQueued({ message: json?.message });
            onBulkChanged && onBulkChanged();
        } else {
            setErrorMessage(json?.message || 'No se pudo programar el envío.');
        }
    };

    const handlePromptStartBulk = () => {
        const pendingList = guests.filter(g => g.whatsapp_status === 'not_sent');
        if (pendingList.length === 0) {
            setErrorMessage('Todos los invitados ya tienen el mensaje enviado.');
            return;
        }

        setConfirmModal({
            isOpen: true,
            title: 'Iniciar envío masivo',
            message: `Se van a enviar ${pendingList.length} invitaciones en segundo plano, de a una y con pausas para proteger el número. Podés cerrar esta ventana o el navegador: el envío sigue solo y ves el avance en el panel.`,
            confirmText: `Iniciar envío (${pendingList.length})`,
            variant: 'info',
            onConfirm: () => {
                setConfirmModal(prev => ({ ...prev, isOpen: false }));
                startServerBulk();
            }
        });
    };

    const stopLegacyBulkQueue = async () => {
        if (!window.confirm('¿Detener los envíos en curso de este evento? Los mensajes que todavía no salieron no se enviarán.')) return;
        try {
            await apiFetch(`/api/events/${event.id}/cancel-bulk-queue`, { method: 'POST' });
        } catch (e) {
            console.error(e);
        } finally {
            setBulkQueued(null);
            onBulkChanged && onBulkChanged();
        }
    };

    const progressPercentage = liveProgress.total > 0
        ? Math.round((liveProgress.current / liveProgress.total) * 100)
        : 0;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-5 bg-zinc-950/75 backdrop-blur-md animate-fade-in font-sans">
            <div className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800 rounded-3xl w-full max-w-4xl max-h-[90vh] flex flex-col shadow-2xl overflow-hidden">
                {/* Editorial Header */}
                <div className="relative bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white px-6 py-5 border-b border-amber-200/15 shrink-0 overflow-hidden">
                    <div className="pointer-events-none absolute -top-20 -left-16 w-56 h-56 rounded-full bg-emerald-500/15 blur-3xl" />
                    <div className="pointer-events-none absolute -bottom-24 right-8 w-64 h-64 rounded-full bg-rose-500/15 blur-3xl" />

                    <div className="relative z-10 flex items-start justify-between gap-4">
                        <div className="flex items-start gap-3.5 min-w-0">
                            <div className="w-11 h-11 rounded-2xl bg-emerald-500/15 border border-emerald-400/25 text-emerald-300 flex items-center justify-center shrink-0 mt-0.5 shadow-inner">
                                <MessageSquare className="w-5 h-5" />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <h2 className="font-serif-luxury text-xl sm:text-2xl font-semibold tracking-tight text-white leading-tight">
                                    Envío de Invitaciones por WhatsApp
                                </h2>
                                <p className="text-xs text-stone-300/85 leading-relaxed">
                                    Enviá automáticamente las invitaciones con pausas de protección anti-spam o copialas de forma individual.
                                </p>
                                <div className="flex flex-wrap items-center gap-2 pt-0.5">
                                    {event?.has_digital_invitation && (
                                        <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-rose-500/20 text-rose-200 border border-rose-400/30 text-[11px] font-semibold">
                                            <Sparkles className="w-3 h-3 text-amber-300" />
                                            Invitación Web activa · link personal sin bot
                                        </span>
                                    )}
                                    <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-white/10 text-stone-200 border border-white/15 text-[11px] font-medium">
                                        <Users className="w-3 h-3 text-amber-200" />
                                        {pendingGuestsCount} {pendingGuestsCount === 1 ? 'pendiente' : 'pendientes'} · {sentGuestsCount} {sentGuestsCount === 1 ? 'enviado' : 'enviados'}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={onClose}
                            disabled={isLiveSending}
                            className="p-2 rounded-xl text-stone-400 hover:text-white hover:bg-white/10 transition-colors disabled:opacity-40 cursor-pointer shrink-0"
                            title={isLiveSending ? "Pausá o detené el envío antes de cerrar" : "Cerrar ventana"}
                        >
                            <X className="w-5 h-5" />
                        </button>
                    </div>
                </div>

                {/* LIVE BULK SENDING PROGRESS PANEL */}
                {isLiveSending ? (
                    <div className="px-6 py-4 bg-gradient-to-r from-emerald-500/10 via-green-500/10 to-teal-500/10 dark:from-emerald-950/60 dark:via-zinc-900 dark:to-teal-950/40 border-b border-emerald-500/25 space-y-3.5 shrink-0">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div className="flex items-center gap-3 min-w-0">
                                <div className="relative flex items-center justify-center shrink-0">
                                    <span className="w-3.5 h-3.5 rounded-full bg-emerald-500 animate-ping absolute" />
                                    <span className="w-3.5 h-3.5 rounded-full bg-emerald-600 relative" />
                                </div>
                                <div className="min-w-0">
                                    <span className="block text-sm font-bold text-stone-900 dark:text-white truncate">
                                        {liveProgress.status === 'sending' && `Enviando ${liveProgress.current} de ${liveProgress.total}: ${liveProgress.currentName}`}
                                        {liveProgress.status === 'waiting' && `Pausa anti-bloqueo... (Siguiente: ${liveProgress.current + 1} de ${liveProgress.total})`}
                                        {liveProgress.status === 'paused' && `Envío en pausa (${liveProgress.current} de ${liveProgress.total})`}
                                    </span>
                                    <p className="text-[11px] text-stone-500 dark:text-zinc-400">
                                        {liveProgress.status === 'waiting'
                                            ? `Próximo mensaje en ${liveProgress.countdown}s para proteger tu línea de WhatsApp.`
                                            : `Procesando invitación por WhatsApp...`}
                                    </p>
                                </div>
                            </div>

                            <div className="flex items-center gap-2 self-end sm:self-auto shrink-0">
                                <button
                                    type="button"
                                    onClick={togglePauseLive}
                                    className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition-all shadow-sm cursor-pointer"
                                >
                                    {isLivePaused ? <Play className="w-3.5 h-3.5 fill-white" /> : <Pause className="w-3.5 h-3.5 fill-white" />}
                                    <span>{isLivePaused ? 'Reanudar' : 'Pausar'}</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={stopLiveBulkSending}
                                    className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold transition-all shadow-sm cursor-pointer"
                                >
                                    <Square className="w-3.5 h-3.5 fill-white" />
                                    <span>Detener</span>
                                </button>
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-xs font-semibold text-stone-700 dark:text-zinc-300">
                                <span>Progreso en vivo</span>
                                <span className="text-emerald-600 dark:text-emerald-400 font-bold">{progressPercentage}% ({liveProgress.current}/{liveProgress.total})</span>
                            </div>
                            <div className="w-full h-2.5 bg-stone-200 dark:bg-zinc-800 rounded-full overflow-hidden">
                                <div
                                    className="h-full bg-gradient-to-r from-emerald-500 to-green-400 transition-all duration-300 rounded-full"
                                    style={{ width: `${progressPercentage}%` }}
                                />
                            </div>
                        </div>

                        <div className="flex items-center gap-2 flex-wrap text-[11px] font-semibold">
                            <span className="px-2.5 py-1 rounded-lg bg-emerald-100 dark:bg-emerald-950/80 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800 flex items-center gap-1.5">
                                <CheckCircle2 className="w-3.5 h-3.5" /> Enviados: {liveStats.success}
                            </span>
                            <span className="px-2.5 py-1 rounded-lg bg-amber-100 dark:bg-amber-950/80 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800 flex items-center gap-1.5">
                                <Clock className="w-3.5 h-3.5" /> Restantes: {Math.max(0, liveProgress.total - liveProgress.current)}
                            </span>
                            {liveStats.failed > 0 && (
                                <span className="px-2.5 py-1 rounded-lg bg-rose-100 dark:bg-rose-950/80 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800 flex items-center gap-1.5">
                                    <AlertCircle className="w-3.5 h-3.5" /> Errores: {liveStats.failed}
                                </span>
                            )}
                            {liveProgress.status === 'waiting' && (
                                <span className="px-2.5 py-1 rounded-lg bg-teal-100 dark:bg-teal-950/80 text-teal-800 dark:text-teal-300 border border-teal-200 dark:border-teal-800 flex items-center gap-1.5 animate-pulse">
                                    ⏱ Pausa activa: {liveProgress.countdown}s
                                </span>
                            )}
                        </div>
                    </div>
                ) : liveProgress.status === 'done' ? (
                    <div className="px-6 py-3.5 bg-emerald-50/90 dark:bg-emerald-950/40 border-b border-emerald-200/80 dark:border-emerald-800/60 flex items-center justify-between gap-4 shrink-0">
                        <div className="flex items-center gap-3">
                            <div className="w-9 h-9 bg-emerald-600 text-white rounded-xl flex items-center justify-center shadow-sm shrink-0">
                                <CheckCircle2 className="w-5 h-5" />
                            </div>
                            <div>
                                <h3 className="text-xs font-bold text-emerald-900 dark:text-emerald-200">¡Envío masivo completado!</h3>
                                <p className="text-[11px] text-stone-600 dark:text-zinc-400">
                                    Se enviaron exitosamente {liveStats.success} mensajes.{liveStats.failed > 0 && ` Hubo ${liveStats.failed} errores.`}
                                </p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setLiveProgress(prev => ({ ...prev, status: 'idle' }))}
                            className="px-3.5 py-1.5 rounded-xl border border-stone-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-semibold hover:bg-stone-50 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                        >
                            Aceptar
                        </button>
                    </div>
                ) : (bulkProgress?.active || (bulkQueued && !bulkProgress?.finished)) ? (
                    <div className="px-6 py-4 bg-emerald-50/80 dark:bg-emerald-950/35 border-b border-emerald-200/80 dark:border-emerald-800/50 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shrink-0">
                        <div className="space-y-1.5 text-xs flex-1 min-w-0">
                            <div className="flex items-center gap-2 font-bold text-emerald-800 dark:text-emerald-300">
                                <Clock className="w-4 h-4 text-emerald-600 dark:text-emerald-400 shrink-0" />
                                <span>
                                    Envío en curso{bulkProgress?.active ? `: ${bulkProgress.sent} de ${bulkProgress.total} enviados (${bulkProgress.percent}%)` : ''}
                                </span>
                            </div>
                            {bulkProgress?.active && (
                                <div className="h-1.5 rounded-full bg-emerald-200/70 dark:bg-emerald-900/50 overflow-hidden max-w-md">
                                    <div className="h-full bg-emerald-600 transition-all" style={{ width: `${bulkProgress.percent}%` }} />
                                </div>
                            )}
                            {bulkProgress?.worker_down && (
                                <p className="text-rose-700 dark:text-rose-300 font-semibold">
                                    ⚠️ El procesador de envíos no está funcionando en el servidor, por eso no sale ningún mensaje. Hay que iniciar el worker de colas (php artisan queue:work, idealmente con Supervisor).
                                </p>
                            )}
                            <p className="text-stone-600 dark:text-zinc-400">
                                {bulkProgress?.waiting
                                    || (bulkProgress?.next_at && !bulkProgress?.worker_down ? `Próximo envío a las ${new Date(bulkProgress.next_at).toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' })} (pausa anti-bloqueo entre mensajes).` : null)
                                    || bulkQueued?.message
                                    || 'Los mensajes salen de a uno, con pausas para proteger el número.'}
                            </p>
                            <p className="text-stone-500 text-[11px]">Podés cerrar esta ventana o el navegador: el envío sigue en el servidor.</p>
                        </div>

                        <div className="flex items-center gap-2 shrink-0">
                            <button
                                type="button"
                                onClick={onClose}
                                className="flex items-center gap-1.5 px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-all shadow-sm cursor-pointer"
                            >
                                <span>Seguir en segundo plano</span>
                            </button>
                            <button
                                type="button"
                                onClick={stopLegacyBulkQueue}
                                className="flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-stone-200 dark:border-zinc-700 text-stone-700 dark:text-zinc-300 text-xs font-semibold hover:border-rose-300 hover:text-rose-600 transition-colors cursor-pointer"
                            >
                                <Square className="w-3.5 h-3.5" />
                                <span>Detener</span>
                            </button>
                        </div>
                    </div>
                ) : (
                    <div className="px-6 py-3.5 bg-stone-50/90 dark:bg-zinc-900/60 border-b border-stone-200/80 dark:border-zinc-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
                        <div className="flex items-center gap-2.5 text-xs text-stone-600 dark:text-zinc-300 min-w-0">
                            <div className="w-7 h-7 rounded-lg bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                                <ShieldAlert className="w-4 h-4" />
                            </div>
                            <span className="font-medium leading-snug">
                                Pausas anti-bloqueo automáticas entre mensajes. El envío sigue en segundo plano aunque cierres el navegador.
                            </span>
                        </div>

                        {pendingGuestsCount > 0 ? (
                            <button
                                type="button"
                                onClick={handlePromptStartBulk}
                                className="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-emerald-600 to-green-600 hover:from-emerald-700 hover:to-green-700 text-white text-xs font-bold shadow-md shadow-emerald-600/20 transition-all active:scale-[0.98] shrink-0 cursor-pointer"
                                title={`Enviar en segundo plano a los ${pendingGuestsCount} invitados pendientes`}
                            >
                                <Play className="w-3.5 h-3.5 fill-white" />
                                <span>Iniciar Envío Masivo ({pendingGuestsCount})</span>
                            </button>
                        ) : (
                            <div className="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 border border-emerald-200/80 dark:border-emerald-800/60 text-xs font-semibold shrink-0">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600 dark:text-emerald-400" />
                                <span>Todos enviados ({sentGuestsCount})</span>
                            </div>
                        )}
                    </div>
                )}

                {/* Active Flyer Notification */}
                {event?.cover_photo_url && (
                    <div className="px-6 py-2.5 bg-gradient-to-r from-rose-50/70 via-[#FFF8F6] to-amber-50/50 dark:from-rose-950/25 dark:via-[#181114] dark:to-amber-950/15 border-b border-rose-200/50 dark:border-rose-900/35 flex items-center gap-3 shrink-0">
                        <img
                            src={event.cover_photo_url}
                            alt="Flyer del evento"
                            className="w-8 h-10 object-cover rounded-lg shadow-sm border border-rose-200/80 dark:border-rose-800/60 shrink-0"
                        />
                        <div className="text-xs leading-snug text-stone-600 dark:text-zinc-300">
                            <span className="font-bold text-rose-700 dark:text-rose-300">Flyer de invitación activo: </span>
                            <span>se enviará automáticamente esta imagen con el texto debajo como pie de foto.</span>
                        </div>
                    </div>
                )}

                {/* Filter & Search Subheader */}
                <div className="px-6 py-3 bg-white dark:bg-[#141012] border-b border-stone-200/70 dark:border-zinc-800/90 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
                    <div className="inline-flex items-center gap-1 p-1 rounded-xl bg-stone-100/90 dark:bg-zinc-900 border border-stone-200/70 dark:border-zinc-800 self-start">
                        <button
                            type="button"
                            onClick={() => setSentStatusFilter('not_sent')}
                            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer ${
                                sentStatusFilter === 'not_sent'
                                    ? 'bg-[#2B1820] text-amber-100 dark:bg-amber-200 dark:text-[#1B1015] shadow-sm'
                                    : 'text-stone-600 dark:text-zinc-400 hover:text-stone-900 dark:hover:text-white'
                            }`}
                        >
                            Pendientes <span className="opacity-75">({pendingGuestsCount})</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setSentStatusFilter('sent')}
                            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer ${
                                sentStatusFilter === 'sent'
                                    ? 'bg-emerald-600 text-white shadow-sm'
                                    : 'text-stone-600 dark:text-zinc-400 hover:text-stone-900 dark:hover:text-white'
                            }`}
                        >
                            Enviados <span className="opacity-80">({sentGuestsCount})</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setSentStatusFilter('all')}
                            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer ${
                                sentStatusFilter === 'all'
                                    ? 'bg-[#2B1820] text-amber-100 dark:bg-amber-200 dark:text-[#1B1015] shadow-sm'
                                    : 'text-stone-600 dark:text-zinc-400 hover:text-stone-900 dark:hover:text-white'
                            }`}
                        >
                            Todos <span className="opacity-75">({guests.length})</span>
                        </button>
                    </div>

                    <div className="flex items-center gap-3 w-full sm:w-auto">
                        <div className="relative flex-1 sm:w-56">
                            <Search className="w-3.5 h-3.5 absolute left-3 top-1/2 -translate-y-1/2 text-stone-400" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Buscar invitado o teléfono..."
                                className="w-full pl-8 pr-7 py-1.5 rounded-xl text-xs bg-stone-50 dark:bg-zinc-900 border border-stone-200/80 dark:border-zinc-700/80 text-stone-800 dark:text-zinc-100 placeholder:text-stone-400 outline-none focus:ring-2 focus:ring-rose-500/20 focus:border-rose-400"
                            />
                            {searchQuery && (
                                <button
                                    type="button"
                                    onClick={() => setSearchQuery('')}
                                    className="absolute right-2 top-1/2 -translate-y-1/2 text-stone-400 hover:text-stone-700 dark:hover:text-zinc-200 cursor-pointer"
                                >
                                    <X className="w-3.5 h-3.5" />
                                </button>
                            )}
                        </div>
                        <span className="text-xs text-stone-500 dark:text-zinc-400 font-medium whitespace-nowrap shrink-0">
                            {filteredGuests.length} {filteredGuests.length === 1 ? 'invitado' : 'invitados'}
                        </span>
                    </div>
                </div>

                {/* Error Banner */}
                {errorMessage && (
                    <div className="mx-6 mt-4 p-3.5 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-900/50 text-rose-700 dark:text-rose-300 text-xs font-semibold flex items-center justify-between gap-3 shrink-0">
                        <div className="flex items-center gap-2 min-w-0">
                            <AlertCircle className="w-4 h-4 shrink-0 text-rose-500" />
                            <span>{errorMessage}</span>
                        </div>
                        <button type="button" onClick={() => setErrorMessage(null)} className="text-rose-600 dark:text-rose-400 font-bold hover:underline shrink-0 cursor-pointer">
                            Cerrar
                        </button>
                    </div>
                )}

                {/* List of Guests with Message Action */}
                <div className="p-5 sm:p-6 overflow-y-auto space-y-3.5 flex-1 bg-stone-50/40 dark:bg-[#0E0A0C]/40">
                    {filteredGuests.length === 0 ? (
                        <div className="text-center py-14 space-y-2">
                            <div className="w-12 h-12 rounded-2xl bg-stone-100 dark:bg-zinc-900 border border-stone-200/80 dark:border-zinc-800 flex items-center justify-center mx-auto text-stone-400">
                                <Filter className="w-5 h-5" />
                            </div>
                            <p className="text-sm font-semibold text-stone-700 dark:text-zinc-300">No hay invitados en esta vista</p>
                            <p className="text-xs text-stone-500 dark:text-zinc-400">Probá cambiando el filtro o limpiando la búsqueda.</p>
                        </div>
                    ) : (
                        filteredGuests.map(guest => {
                            const isSent = guest.whatsapp_status === 'sent';
                            const msgPreview = formatMessage(guest);
                            const isSendingNow = currentSendingId === guest.id || sendingAutoId === guest.id;
                            const hasError = guestErrors[guest.id];
                            const isExpanded = expandedGuestId === guest.id;
                            const passes = Math.max(1, guest.passes || 1);

                            return (
                                <div
                                    key={guest.id}
                                    className={`p-4 rounded-2xl border transition-all space-y-3 ${
                                        isSendingNow
                                            ? 'bg-amber-50/60 dark:bg-amber-950/25 border-amber-400 dark:border-amber-600 ring-2 ring-amber-400/25 shadow-sm'
                                            : isSent
                                            ? 'bg-white/70 dark:bg-zinc-900/45 border-stone-200/80 dark:border-zinc-800/80'
                                            : hasError
                                            ? 'bg-rose-50/50 dark:bg-rose-950/25 border-rose-300 dark:border-rose-800'
                                            : 'bg-white dark:bg-[#171214] border-stone-200/80 dark:border-zinc-800/90 hover:border-stone-300 dark:hover:border-zinc-700 shadow-sm'
                                    }`}
                                >
                                    {/* Top Row: Guest Identity + Action Buttons (never clips or overflows) */}
                                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                        <div className="flex items-center gap-2 flex-wrap min-w-0">
                                            <span className="font-bold text-sm text-stone-900 dark:text-white truncate">{guest.name}</span>
                                            <span className="text-[11px] font-mono text-stone-500 dark:text-zinc-400 bg-stone-100 dark:bg-zinc-800/90 px-2 py-0.5 rounded-lg border border-stone-200/70 dark:border-zinc-700/70">
                                                {guest.phone}
                                            </span>
                                            <span
                                                className="inline-flex items-center gap-1 text-[11px] font-semibold text-teal-700 dark:text-teal-300 bg-teal-50 dark:bg-teal-950/40 px-2.5 py-0.5 rounded-full border border-teal-200/80 dark:border-teal-800/60"
                                                title="Lugares reservados en la invitación"
                                            >
                                                🎟️ {passes} {passes === 1 ? 'persona' : 'personas'}
                                            </span>

                                            {['confirmed', 'attended'].includes(guest.status) && guest.confirmed_passes > 0 && guest.confirmed_passes !== guest.passes && (
                                                <span className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400" title="Lo que respondió el invitado">
                                                    ✅ confirmaron {guest.confirmed_passes}
                                                </span>
                                            )}

                                            {isSendingNow && (
                                                <span className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-800 dark:text-amber-300 bg-amber-100 dark:bg-amber-950/80 px-2.5 py-0.5 rounded-full border border-amber-300 dark:border-amber-700 animate-pulse">
                                                    <Clock className="w-3 h-3" /> Enviando...
                                                </span>
                                            )}

                                            {isSent && (
                                                <span className="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-950/50 px-2.5 py-0.5 rounded-full border border-emerald-200/80 dark:border-emerald-800/60">
                                                    <CheckCircle2 className="w-3 h-3" /> Enviado
                                                </span>
                                            )}

                                            {hasError && !isSent && (
                                                <span className="inline-flex items-center gap-1 text-[10px] font-bold text-rose-700 dark:text-rose-300 bg-rose-50 dark:bg-rose-950/60 px-2.5 py-0.5 rounded-full border border-rose-200 dark:border-rose-800" title={hasError}>
                                                    <AlertCircle className="w-3 h-3" /> Error: {hasError}
                                                </span>
                                            )}
                                        </div>

                                        {/* Actions */}
                                        {isSent ? (
                                            <div className="flex items-center gap-2 flex-wrap shrink-0">
                                                <button
                                                    type="button"
                                                    onClick={() => handleCopyClick(guest)}
                                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-stone-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-semibold text-stone-700 dark:text-zinc-200 hover:bg-stone-50 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                                                    title="Copiar texto del mensaje"
                                                >
                                                    {copiedId === guest.id ? (
                                                        <>
                                                            <Check className="w-3.5 h-3.5 text-emerald-500" />
                                                            <span className="text-emerald-600 dark:text-emerald-400">Copiado</span>
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Copy className="w-3.5 h-3.5" />
                                                            <span>Copiar mensaje</span>
                                                        </>
                                                    )}
                                                </button>
                                            </div>
                                        ) : (
                                            <div className="flex items-center gap-1.5 flex-wrap shrink-0">
                                                <button
                                                    type="button"
                                                    onClick={() => handleAutoSend(guest)}
                                                    disabled={isSendingNow || isLiveSending}
                                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-all shadow-sm active:scale-[0.98] disabled:opacity-50 cursor-pointer"
                                                    title="Enviar individualmente de forma automática"
                                                >
                                                    <Sparkles className="w-3.5 h-3.5 text-amber-200" />
                                                    <span>{isSendingNow ? 'Enviando...' : 'Enviar ahora'}</span>
                                                </button>

                                                <button
                                                    type="button"
                                                    onClick={() => handleCopyClick(guest)}
                                                    className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-stone-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-semibold text-stone-700 dark:text-zinc-200 hover:bg-stone-50 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                                                    title="Copiar texto del mensaje"
                                                >
                                                    {copiedId === guest.id ? (
                                                        <>
                                                            <Check className="w-3.5 h-3.5 text-emerald-500" />
                                                            <span className="text-emerald-600 dark:text-emerald-400">Copiado</span>
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Copy className="w-3.5 h-3.5" />
                                                            <span>Copiar</span>
                                                        </>
                                                    )}
                                                </button>

                                                <button
                                                    type="button"
                                                    onClick={() => handleSendClick(guest)}
                                                    className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-[#2B1820] hover:bg-[#3B212C] dark:bg-zinc-800 dark:hover:bg-zinc-700 text-amber-100 dark:text-white text-xs font-semibold transition-all shadow-sm active:scale-[0.98] cursor-pointer"
                                                    title="Abrir WhatsApp Web manualmente"
                                                >
                                                    <Send className="w-3.5 h-3.5" />
                                                    <span>Abrir Web</span>
                                                    <ExternalLink className="w-3 h-3 opacity-70" />
                                                </button>
                                            </div>
                                        )}
                                    </div>

                                    {/* Bottom Row: Full-width clean message preview (wrapper holds padding so line-clamp never slices text) */}
                                    <div className="rounded-xl bg-stone-50/90 dark:bg-zinc-900/75 border border-stone-200/70 dark:border-zinc-800/80 px-3.5 py-2.5">
                                        <p className={`text-xs text-stone-600 dark:text-zinc-300 leading-relaxed whitespace-pre-line break-words ${isExpanded ? '' : 'line-clamp-2'}`}>
                                            {msgPreview}
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() => setExpandedGuestId(isExpanded ? null : guest.id)}
                                            className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-rose-700 dark:text-amber-300 hover:underline cursor-pointer"
                                        >
                                            {isExpanded ? (
                                                <>
                                                    <ChevronUp className="w-3.5 h-3.5" />
                                                    <span>Ocultar mensaje</span>
                                                </>
                                            ) : (
                                                <>
                                                    <ChevronDown className="w-3.5 h-3.5" />
                                                    <span>Ver mensaje completo</span>
                                                </>
                                            )}
                                        </button>
                                    </div>
                                </div>
                            );
                        })
                    )}
                </div>

                {/* Footer */}
                <div className="px-6 py-4 border-t border-stone-200/70 dark:border-zinc-800 flex items-center justify-between gap-4 bg-white dark:bg-[#141012] shrink-0">
                    <span className="text-xs text-stone-500 dark:text-zinc-400">
                        Mostrando <strong className="text-stone-800 dark:text-zinc-200">{filteredGuests.length}</strong> de{' '}
                        <strong className="text-stone-800 dark:text-zinc-200">{guests.length}</strong> invitados
                    </span>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={isLiveSending}
                        className="px-5 py-2.5 rounded-xl border border-stone-200 dark:border-zinc-700 bg-stone-50 dark:bg-zinc-900 text-xs font-semibold text-stone-700 dark:text-zinc-200 hover:bg-stone-100 dark:hover:bg-zinc-800 transition-colors disabled:opacity-50 cursor-pointer"
                    >
                        Cerrar ventana
                    </button>
                </div>
            </div>

            <ConfirmModal
                isOpen={confirmModal.isOpen}
                onClose={() => setConfirmModal(prev => ({ ...prev, isOpen: false }))}
                onConfirm={confirmModal.onConfirm}
                title={confirmModal.title}
                message={confirmModal.message}
                confirmText={confirmModal.confirmText}
                variant={confirmModal.variant}
            />
        </div>
    );
}

