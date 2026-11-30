import React, { useState, useEffect } from 'react';
import { Calendar, Heart, MapPin, User, Plus, Edit2, CheckCircle2, ShieldCheck, RefreshCw, Trash2, Eye, Sparkles, Music, Tv, Copy, Check, ExternalLink, Lock } from 'lucide-react';
import ConfirmModal from './ConfirmModal';
import EventInvitationSettingsModal from './EventInvitationSettingsModal';
import EventSongSuggestionsModal from './EventSongSuggestionsModal';
import EventDedicationsManagerModal from './EventDedicationsManagerModal';
import { apiFetch } from '../api';
import { getPlanLabel } from '../plans';
import { ContractPanel, PendingContractsBanner } from './ContractPanel';

export default function EventsManagement({ onOpenCreateEvent, onSelectEvent, onEditEvent, onDeleteEvent }) {
    const [events, setEvents] = useState([]);
    const [planners, setPlanners] = useState([]);
    const [loading, setLoading] = useState(true);
    const [updatingId, setUpdatingId] = useState(null);
    const [deletingId, setDeletingId] = useState(null);
    const [successMsg, setSuccessMsg] = useState(null);
    const [errorMsg, setErrorMsg] = useState(null);
    const [confirmModal, setConfirmModal] = useState({ isOpen: false, title: '', message: '', onConfirm: null });

    // Modals state for interactive features
    const [invitationSettingsEvent, setInvitationSettingsEvent] = useState(null);
    const [songSuggestionsEvent, setSongSuggestionsEvent] = useState(null);
    const [dedicationsEvent, setDedicationsEvent] = useState(null);
    const [copiedId, setCopiedId] = useState(null);

    useEffect(() => {
        loadData();
    }, []);

    const loadData = async () => {
        setLoading(true);
        try {
            const [resEvents, resPlanners] = await Promise.all([
                apiFetch('/api/event'),
                apiFetch('/api/planners')
            ]);

            setEvents(resEvents.json?.events || []);
            setPlanners(resPlanners.json || []);
        } catch (err) {
            console.error(err);
        } finally {
            setLoading(false);
        }
    };

    const handleReassign = async (eventId, newUserId) => {
        setUpdatingId(eventId);
        setErrorMsg(null);
        try {
            const { ok } = await apiFetch(`/api/event/${eventId}`, {
                method: 'PUT',
                body: JSON.stringify({ user_id: newUserId })
            });

            if (ok) {
                setSuccessMsg('Asignación de Wedding Planner actualizada correctamente.');
                loadData();
            } else {
                setErrorMsg('Error al reasignar el evento.');
            }
        } catch (err) {
            console.error(err);
            setErrorMsg('Error de conexión al reasignar.');
        } finally {
            setUpdatingId(null);
        }
    };

    const setEventContract = (eventId, contract) => {
        setEvents(list => list.map(e => (e.id === eventId ? { ...e, contract } : e)));
    };

    // From the reminder banner: scroll to that event's card
    const scrollToEvent = (item) => {
        const card = document.getElementById(`event-card-${item.id}`);
        if (!card) return;
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        card.classList.add('ring-2', 'ring-rose-400');
        setTimeout(() => card.classList.remove('ring-2', 'ring-rose-400'), 2000);
    };

    const handleDelete = (ev) => {
        setConfirmModal({
            isOpen: true,
            title: 'Eliminar Evento',
            message: `¿Estás seguro de eliminar el evento "${ev.title}"? Esta acción eliminará también todos sus invitados de forma permanente.`,
            confirmText: 'Sí, eliminar evento',
            variant: 'danger',
            onConfirm: async () => {
                setConfirmModal(prev => ({ ...prev, isOpen: false }));
                setDeletingId(ev.id);
                setErrorMsg(null);
                try {
                    const { ok, json } = await apiFetch(`/api/event/${ev.id}`, { method: 'DELETE' });
                    if (ok) {
                        setSuccessMsg(`Evento "${ev.title}" eliminado correctamente.`);
                        if (onDeleteEvent) onDeleteEvent(ev.id);
                        loadData();
                    } else {
                        setErrorMsg(json?.message || 'Error al eliminar el evento.');
                    }
                } catch (err) {
                    console.error(err);
                    setErrorMsg('Error de conexión al eliminar evento.');
                } finally {
                    setDeletingId(null);
                }
            }
        });
    };

    const handleToggleEnable = async (ev) => {
        setUpdatingId(ev.id);
        setErrorMsg(null);
        try {
            const { ok } = await apiFetch(`/api/event/${ev.id}`, {
                method: 'PUT',
                body: JSON.stringify({ is_enabled: !ev.is_enabled })
            });

            if (ok) {
                setSuccessMsg(`Estado del evento "${ev.title}" actualizado.`);
                loadData();
            } else {
                setErrorMsg('Error al actualizar estado del evento.');
            }
        } catch (err) {
            console.error(err);
            setErrorMsg('Error de conexión.');
        } finally {
            setUpdatingId(null);
        }
    };

    return (
        <div className="space-y-6 animate-fade-in font-sans">
            {/* Editorial Hero Header */}
            <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-24 right-10 w-72 h-72 rounded-full bg-amber-400/10 blur-3xl" />
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="relative z-10 p-6 sm:p-7 flex flex-col sm:flex-row sm:items-center justify-between gap-5">
                    <div className="space-y-2">
                        <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                            <Calendar className="w-3 h-3" /> Administración de Eventos
                        </span>
                        <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight text-white">
                            Gestión de Eventos y Licencias
                        </h2>
                        <p className="text-xs text-stone-300/85 max-w-2xl">
                            Creá eventos, gestioná planes de invitados, asigná planners y habilitá o deshabilitá envíos por WhatsApp por evento.
                        </p>
                    </div>

                    <button
                        type="button"
                        onClick={() => onOpenCreateEvent()}
                        className="flex items-center gap-2 px-5 py-3 rounded-xl bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 text-[#1B1015] text-xs font-bold transition-all shadow-lg shadow-black/25 active:scale-[0.98] shrink-0 self-start sm:self-center cursor-pointer"
                    >
                        <Plus className="w-4 h-4" />
                        <span>Crear Nuevo Evento</span>
                    </button>
                </div>
            </div>

            <PendingContractsBanner type="event" onOpen={scrollToEvent} />

            {/* Notification */}
            {successMsg && (
                <div className="p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-900 text-emerald-800 dark:text-emerald-300 text-xs font-semibold flex items-center justify-between shadow-sm">
                    <div className="flex items-center gap-2">
                        <CheckCircle2 className="w-4 h-4 text-emerald-500" />
                        <span>{successMsg}</span>
                    </div>
                    <button type="button" onClick={() => setSuccessMsg(null)} className="text-emerald-600 dark:text-emerald-400 hover:underline text-xs cursor-pointer">Cerrar</button>
                </div>
            )}

            {/* List of Events */}
            {loading ? (
                <div className="text-center py-12 text-stone-400 text-xs font-semibold">Cargando eventos...</div>
            ) : events.length === 0 ? (
                <div className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800 rounded-3xl p-12 text-center text-stone-500 text-xs font-semibold">
                    No hay eventos registrados en el sistema.
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    {events.map((ev) => (
                        <div
                            key={ev.id}
                            id={`event-card-${ev.id}`}
                            className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 rounded-3xl p-6 shadow-sm hover:shadow-lg hover:border-amber-300/70 dark:hover:border-amber-800/60 transition-all space-y-4 flex flex-col justify-between"
                        >
                            <div className="space-y-3">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="space-y-1">
                                        <div className="flex items-center gap-2">
                                            <Heart className="w-4 h-4 text-rose-500 fill-rose-500/20 shrink-0" />
                                            <h3 className="font-serif-luxury font-semibold text-lg text-stone-900 dark:text-white tracking-tight">
                                                {ev.couple_names || ev.title}
                                            </h3>
                                        </div>
                                        <p className="text-xs font-medium text-stone-500 dark:text-zinc-400">{ev.title}</p>
                                    </div>

                                    {/* Action Buttons: Edit & Delete */}
                                    <div className="flex items-center gap-1.5 shrink-0">
                                        <button
                                            onClick={() => onEditEvent && onEditEvent(ev)}
                                            className="p-2 rounded-xl bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300 hover:bg-amber-500 hover:text-white dark:hover:bg-amber-500 transition-colors"
                                            title="Editar Evento"
                                        >
                                            <Edit2 className="w-4 h-4" />
                                        </button>

                                        <button
                                            onClick={() => handleDelete(ev)}
                                            disabled={deletingId === ev.id}
                                            className="p-2 rounded-xl bg-rose-50 dark:bg-rose-950/40 text-rose-600 dark:text-rose-400 hover:bg-rose-600 hover:text-white transition-colors disabled:opacity-50"
                                            title="Eliminar Evento"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    </div>
                                </div>

                                {/* Details & Monetization Badges */}
                                <div className="flex flex-wrap gap-2 text-xs font-semibold text-zinc-600 dark:text-zinc-400 pt-2">
                                    {/* Enablement Badge / Button */}
                                    <button
                                        onClick={() => handleToggleEnable(ev)}
                                        disabled={updatingId === ev.id}
                                        className={`flex items-center gap-1.5 px-3 py-1.5 rounded-xl border text-xs font-bold transition-all ${
                                            ev.is_enabled
                                                ? 'bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800/60 hover:bg-emerald-100'
                                                : 'bg-rose-50 dark:bg-rose-950/40 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-800/60 hover:bg-rose-100'
                                        }`}
                                    >
                                        <span>{ev.is_enabled ? '🟢 Habilitado' : '🔒 Deshabilitado'}</span>
                                    </button>

                                    {/* Plan Badge */}
                                    <div className="flex items-center gap-1.5 bg-amber-50 dark:bg-amber-950/40 text-amber-800 dark:text-amber-300 px-3 py-1.5 rounded-xl border border-amber-200/60 dark:border-amber-800/60 font-bold">
                                        <span>{getPlanLabel(ev.plan_type, ev.max_guests, { emoji: true })}</span>
                                    </div>

                                    {/* Deadline RSVP Badge */}
                                    {(ev.event_date || ev.rsvp_deadline_date) && (
                                        <div className="flex items-center gap-1.5 bg-blue-50 dark:bg-blue-950/40 text-blue-800 dark:text-blue-300 px-3 py-1.5 rounded-xl border border-blue-200/60 dark:border-blue-800/60 font-bold" title="Límite para confirmar asistencia">
                                            <span>⏰ RSVP: {ev.rsvp_deadline_date
                                                ? `hasta el ${ev.rsvp_deadline_date.split('-').reverse().join('/')}`
                                                : `${ev.rsvp_deadline_days ?? 7} días antes`}</span>
                                        </div>
                                    )}

                                    {ev.event_date && (
                                        <div className="flex items-center gap-1.5 bg-zinc-100 dark:bg-zinc-800/60 px-3 py-1.5 rounded-xl border border-zinc-200/60 dark:border-zinc-700/60">
                                            <Calendar className="w-3.5 h-3.5 text-amber-500 shrink-0" />
                                            <span>{ev.event_date}</span>
                                        </div>
                                    )}
                                    {ev.location && (
                                        <div className="flex items-center gap-1.5 bg-zinc-100 dark:bg-zinc-800/60 px-3 py-1.5 rounded-xl border border-zinc-200/60 dark:border-zinc-700/60">
                                            <MapPin className="w-3.5 h-3.5 text-rose-500 shrink-0" />
                                            <span className="truncate max-w-[180px]">{ev.location}</span>
                                        </div>
                                    )}
                                </div>
                            </div>

                            <div className="space-y-3 pt-3 border-t border-zinc-100 dark:border-zinc-800/80">
                                {/* Signed contract (the admin gets WhatsApp reminders while it is missing) */}
                                <ContractPanel
                                    type="event"
                                    id={ev.id}
                                    contract={ev.contract}
                                    onChanged={(contract) => setEventContract(ev.id, contract)}
                                    showToast={setSuccessMsg}
                                    compact
                                />

                                {/* Reassignment Selector */}
                                <div className="bg-zinc-50/60 dark:bg-zinc-800/30 p-3.5 rounded-2xl space-y-2 border border-zinc-200/50 dark:border-zinc-800/50">
                                    <label className="block text-[11px] font-black text-zinc-700 dark:text-zinc-300 uppercase tracking-wider">
                                        Wedding Planner Asignada:
                                    </label>

                                    <div className="flex items-center gap-2">
                                        <select
                                            disabled={updatingId === ev.id}
                                            value={ev.user_id || ''}
                                            onChange={(e) => handleReassign(ev.id, e.target.value)}
                                            className="w-full text-xs font-bold rounded-xl border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-800 text-zinc-900 dark:text-white p-2.5 outline-none focus:ring-2 focus:ring-amber-500 shadow-sm"
                                        >
                                            {planners.map(p => (
                                                <option key={p.id} value={p.id}>
                                                    {p.name} ({p.role === 'admin' ? 'Administrador' : 'Planner'})
                                                </option>
                                            ))}
                                        </select>

                                        {updatingId === ev.id && (
                                            <RefreshCw className="w-4 h-4 text-amber-500 animate-spin shrink-0" />
                                        )}
                                    </div>
                                </div>

                                {/* Interactive Tools Buttons: this screen is admin-only, who always has the full suite */}
                                {!ev.has_digital_invitation && (
                                    <div className="flex items-center gap-1.5 text-[11px] font-bold text-zinc-500 dark:text-zinc-400" title="Los invitados ven la página básica y la planner la demo hasta que se habilite">
                                        <Lock className="w-3.5 h-3.5" />
                                        <span>Invitación Digital no contratada (solo visible para el admin)</span>
                                    </div>
                                )}
                                {(
                                <div className="grid grid-cols-3 gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setInvitationSettingsEvent(ev)}
                                        className="py-2 px-2 rounded-xl bg-zinc-100 dark:bg-zinc-800 hover:bg-amber-500 hover:text-white dark:hover:bg-amber-500 text-zinc-700 dark:text-zinc-300 text-[11px] font-black transition-all flex items-center justify-center gap-1 border border-zinc-200 dark:border-zinc-700/60 shadow-sm"
                                        title="Configurar Spotify, Regalos y Dress Code"
                                    >
                                        <Sparkles className="w-3.5 h-3.5 text-amber-500" />
                                        <span>Invitación</span>
                                    </button>

                                    <button
                                        type="button"
                                        onClick={() => setSongSuggestionsEvent(ev)}
                                        className="py-2 px-2 rounded-xl bg-zinc-100 dark:bg-zinc-800 hover:bg-emerald-500 hover:text-white dark:hover:bg-emerald-500 text-zinc-700 dark:text-zinc-300 text-[11px] font-black transition-all flex items-center justify-center gap-1 border border-zinc-200 dark:border-zinc-700/60 shadow-sm"
                                        title="Ver canciones pedidas para el DJ"
                                    >
                                        <Music className="w-3.5 h-3.5 text-emerald-500" />
                                        <span>DJ Playlist</span>
                                    </button>

                                    <button
                                        type="button"
                                        onClick={() => setDedicationsEvent(ev)}
                                        className="py-2 px-2 rounded-xl bg-zinc-100 dark:bg-zinc-800 hover:bg-rose-500 hover:text-white dark:hover:bg-rose-500 text-zinc-700 dark:text-zinc-300 text-[11px] font-black transition-all flex items-center justify-center gap-1 border border-zinc-200 dark:border-zinc-700/60 shadow-sm"
                                        title="Moderar dedicatorias y pantalla de proyector"
                                    >
                                        <Tv className="w-3.5 h-3.5 text-rose-500" />
                                        <span>Proyector</span>
                                    </button>
                                </div>
                                )}

                                {/* Select Event Action */}
                                <button
                                    onClick={() => onSelectEvent(ev)}
                                    className="w-full flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-gradient-to-r from-rose-500 to-amber-500 hover:from-rose-600 hover:to-amber-600 text-white text-xs font-black shadow-md transition-all active:scale-95"
                                >
                                    <Eye className="w-4 h-4" />
                                    <span>Ver Confirmaciones de este Evento</span>
                                </button>
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {invitationSettingsEvent && (
                <EventInvitationSettingsModal
                    event={invitationSettingsEvent}
                    onClose={() => setInvitationSettingsEvent(null)}
                    onUpdated={() => {
                        loadData();
                        setInvitationSettingsEvent(null);
                    }}
                />
            )}

            {songSuggestionsEvent && (
                <EventSongSuggestionsModal
                    event={songSuggestionsEvent}
                    onClose={() => setSongSuggestionsEvent(null)}
                />
            )}

            {dedicationsEvent && (
                <EventDedicationsManagerModal
                    event={dedicationsEvent}
                    onClose={() => setDedicationsEvent(null)}
                />
            )}

            <ConfirmModal
                isOpen={confirmModal.isOpen}
                onClose={() => setConfirmModal(prev => ({ ...prev, isOpen: false }))}
                onConfirm={confirmModal.onConfirm}
                title={confirmModal.title}
                message={confirmModal.message}
                confirmText={confirmModal.confirmText}
                variant="danger"
            />
        </div>
    );
}
