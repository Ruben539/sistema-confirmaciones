import React, { useState, useEffect } from 'react';
import {
    Sparkles, Music, Disc, Gift, Tv, ExternalLink, Copy, Check, Send,
    Share2, Eye, QrCode, Settings, Calendar, Heart, ShieldCheck, Lock, Radio, X, Trophy, MapPin, Link2
} from 'lucide-react';
import EventInvitationSettingsModal from './EventInvitationSettingsModal';
import DigitalInvitationDemo from './DigitalInvitationDemo';
import EventSongSuggestionsModal from './EventSongSuggestionsModal';
import EventDedicationsManagerModal from './EventDedicationsManagerModal';
import EventTriviaLeaderboardModal from './EventTriviaLeaderboardModal';
import { apiFetch } from '../api';

const formatEventDate = (iso) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
    if (!m) return null;
    const months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    const monthName = months[parseInt(m[2], 10) - 1] || m[2];
    return `${parseInt(m[3], 10)} ${monthName} ${m[1]}`;
};

export default function EventInteractivePanel({ event, user, guests = [], onUpdateEvent, onOpenWhatsAppModal, showToast }) {
    const [isSettingsOpen, setIsSettingsOpen] = useState(false);
    const [isSongsOpen, setIsSongsOpen] = useState(false);
    const [isDedicationsOpen, setIsDedicationsOpen] = useState(false);
    const [isTriviaOpen, setIsTriviaOpen] = useState(false);
    const [isLiveCameraModalOpen, setIsLiveCameraModalOpen] = useState(false);

    const [songsCount, setSongsCount] = useState(0);
    const [dedicationsCount, setDedicationsCount] = useState(0);
    const [triviaCount, setTriviaCount] = useState(0);
    const [copiedUrl, setCopiedUrl] = useState(null);
    const [spotifyMeta, setSpotifyMeta] = useState(null);

    useEffect(() => {
        if (!event?.id) return;
        fetchCounts();
        if (event?.spotify_url) {
            fetchSpotifyMeta();
        } else {
            setSpotifyMeta(null);
        }
    }, [event?.id, event?.spotify_url]);

    const fetchSpotifyMeta = async () => {
        try {
            const { ok, json } = await apiFetch(`/api/spotify/resolve?url=${encodeURIComponent(event.spotify_url)}`);
            if (ok && json?.data) {
                setSpotifyMeta(json.data);
            }
        } catch (e) {
            console.error(e);
        }
    };

    const fetchCounts = async () => {
        try {
            const [songsRes, dedRes, triviaRes] = await Promise.all([
                apiFetch(`/api/events/${event.id}/song-suggestions`),
                apiFetch(`/api/events/${event.id}/dedications`),
                apiFetch(`/api/events/${event.id}/trivia-leaderboard`),
            ]);

            if (songsRes.ok && songsRes.json?.total !== undefined) {
                setSongsCount(songsRes.json.total);
            }
            if (dedRes.ok && Array.isArray(dedRes.json)) {
                setDedicationsCount(dedRes.json.length);
            }
            if (triviaRes.ok && triviaRes.json?.total !== undefined) {
                setTriviaCount(triviaRes.json.total);
            }
        } catch (e) {
            console.error(e);
        }
    };

    if (!event) {
        return (
            <div className="p-12 text-center bg-[#FFFDFB] dark:bg-[#141012] rounded-3xl border border-stone-200/80 dark:border-zinc-800 shadow-sm space-y-4 max-w-lg mx-auto my-12 animate-fade-in font-sans">
                <div className="w-16 h-16 rounded-2xl bg-gradient-to-br from-rose-50 to-amber-50 dark:from-rose-950/50 dark:to-amber-950/40 text-rose-600 dark:text-rose-400 flex items-center justify-center mx-auto border border-rose-200/60 dark:border-rose-900/40 shadow-sm">
                    <Heart className="w-7 h-7" />
                </div>
                <div className="space-y-1.5">
                    <h3 className="font-serif-luxury text-2xl font-semibold text-stone-900 dark:text-stone-100">
                        Sin evento seleccionado
                    </h3>
                    <p className="text-xs text-stone-500 dark:text-zinc-400 leading-relaxed max-w-xs mx-auto">
                        Seleccioná un evento desde la barra superior para diseñar su invitación digital y gestionar las funciones de la fiesta.
                    </p>
                </div>
            </div>
        );
    }

    const isAdmin = user?.role === 'admin';
    const isEventActive = event.is_active !== false;

    // Planners see the demo until the add-on is enabled; the admin always gets the full suite
    if (!event.has_digital_invitation && !isAdmin) {
        return <DigitalInvitationDemo event={event} user={user} showToast={showToast} onEnabled={onUpdateEvent} />;
    }

    const handleEnableAddon = async () => {
        if (!isEventActive) return;
        if (!window.confirm(`¿Habilitar la Invitación Digital para el evento de ${event.couple_names || event.title}? Desde ese momento la ven los invitados y la planner puede configurarla.`)) return;
        const { ok, json } = await apiFetch(`/api/event/${event.id}`, {
            method: 'PUT',
            body: JSON.stringify({ digital_invitation_addon: true }),
        });
        if (ok && json?.event) {
            if (showToast) showToast('Invitación Digital habilitada para este evento.');
            if (onUpdateEvent) onUpdateEvent(json.event);
        } else if (showToast) {
            showToast(json?.message || 'No se pudo habilitar la Invitación Digital.');
        }
    };

    const publicInvitationUrl = `${window.location.origin}/evento/${event.public_code}/invitacion`;
    const projectionUrl = `${window.location.origin}/evento/${event.public_code}/proyeccion`;
    const liveBroadcastUrl = `${window.location.origin}/evento/${event.public_code}/en-vivo`;
    const dedicationUploadUrl = `${window.location.origin}/evento/${event.public_code}/dedicatoria`;

    const handleCopy = (url, key, label = '¡Enlace copiado al portapapeles!') => {
        navigator.clipboard.writeText(url);
        setCopiedUrl(key);
        if (showToast) showToast(label);
        setTimeout(() => setCopiedUrl(null), 2500);
    };

    const hasSpotify = !!event.spotify_url;
    const hasGifts = !!(event.gift_settings?.cbu || event.gift_settings?.cvu || event.gift_settings?.alias);
    const formattedDate = formatEventDate(event.event_date);
    const coupleTitle = event.couple_names || event.title;
    const customGiftsCount = Array.isArray(event.gift_settings?.custom_gifts) ? event.gift_settings.custom_gifts.length : 0;
    const pendingSendCount = Array.isArray(guests) ? guests.filter((g) => g.whatsapp_status !== 'sent' && g.phone).length : 0;

    return (
        <div className="space-y-6 font-sans animate-fade-in">
            {/* Finished / Read-only Event Notice */}
            {!isEventActive && (
                <div className="px-5 py-3.5 rounded-2xl bg-stone-100/90 dark:bg-zinc-900/80 border border-stone-200 dark:border-zinc-800 flex items-center gap-3 text-xs text-stone-700 dark:text-zinc-300">
                    <div className="w-8 h-8 rounded-xl bg-stone-200/80 dark:bg-zinc-800 text-stone-600 dark:text-zinc-400 flex items-center justify-center shrink-0">
                        <Lock className="w-4 h-4" />
                    </div>
                    <div className="leading-relaxed">
                        <strong className="text-stone-900 dark:text-white">Evento finalizado — Modo solo lectura.</strong>{' '}
                        Podés consultar las canciones pedidas, recuerdos, podio de trivia y copiar enlaces, pero la edición de la invitación está deshabilitada.
                    </div>
                </div>
            )}

            {/* Admin preparing the invitation of an event without the add-on */}
            {!event.has_digital_invitation && isAdmin && (
                <div className="p-4 sm:p-5 rounded-2xl bg-gradient-to-r from-amber-50 via-[#FFFBF2] to-rose-50/70 dark:from-amber-950/35 dark:via-[#1B1310] dark:to-rose-950/30 border border-amber-200/80 dark:border-amber-800/40 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-sm">
                    <div className="flex items-start gap-3 text-xs text-amber-950 dark:text-amber-200/90 leading-relaxed">
                        <div className="w-9 h-9 rounded-xl bg-amber-500/15 text-amber-600 dark:text-amber-400 flex items-center justify-center shrink-0 border border-amber-500/20">
                            <ShieldCheck className="w-5 h-5" />
                        </div>
                        <span>
                            <strong className="font-bold">Invitación Digital pendiente de activación.</strong> Como admin podés diseñarla y dejarla lista,
                            pero los invitados verán la confirmación básica y la planner verá la demo hasta que la habilites.
                        </span>
                    </div>
                    <button
                        type="button"
                        onClick={handleEnableAddon}
                        disabled={!isEventActive}
                        className="shrink-0 px-5 py-2.5 rounded-xl bg-gradient-to-r from-amber-500 to-rose-500 hover:from-amber-600 hover:to-rose-600 disabled:opacity-50 disabled:cursor-not-allowed text-white text-xs font-bold shadow-md transition-all cursor-pointer"
                    >
                        Habilitar para este evento
                    </button>
                </div>
            )}

            {/* EDITORIAL HERO HEADER BANNER */}
            <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                {/* Subtle ambient radial glows */}
                <div className="pointer-events-none absolute -top-24 -left-24 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-28 right-10 w-80 h-80 rounded-full bg-amber-400/10 blur-3xl" />

                {/* Subtle hairline inner border */}
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="relative z-10 p-6 sm:p-8 flex flex-col lg:flex-row lg:items-center justify-between gap-6">
                    {/* Left: Editorial Identity & Event Metadata */}
                    <div className="flex items-start gap-5 min-w-0">
                        {event.cover_photo_url ? (
                            <div className="hidden sm:block w-24 h-28 rounded-2xl overflow-hidden border border-amber-200/25 shadow-xl shrink-0 relative bg-black/30">
                                <img
                                    src={event.cover_photo_url}
                                    alt={coupleTitle}
                                    className="w-full h-full object-cover"
                                />
                                <div className="absolute inset-0 bg-gradient-to-t from-black/40 via-transparent to-transparent" />
                            </div>
                        ) : (
                            <div className="hidden sm:flex w-20 h-24 rounded-2xl bg-gradient-to-b from-amber-200/15 to-rose-500/10 border border-amber-200/20 items-center justify-center shrink-0 shadow-inner">
                                <Heart className="w-7 h-7 text-amber-200/80" />
                            </div>
                        )}

                        <div className="space-y-2.5 min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                                    <Sparkles className="w-3 h-3" /> Invitación & Fiesta
                                </span>
                                {event.has_digital_invitation && (
                                    <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-400/25 text-emerald-300 text-[10px] font-semibold">
                                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" />
                                        Activa
                                    </span>
                                )}
                                {!isEventActive && (
                                    <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-white/10 border border-white/15 text-stone-300 text-[10px] font-semibold">
                                        <Lock className="w-3 h-3" /> Finalizado
                                    </span>
                                )}
                            </div>

                            <h2 className="font-serif-luxury text-3xl sm:text-4xl font-semibold tracking-tight text-white leading-tight truncate">
                                {coupleTitle}
                            </h2>

                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-stone-300/85">
                                {formattedDate && (
                                    <span className="inline-flex items-center gap-1.5">
                                        <Calendar className="w-3.5 h-3.5 text-amber-300/80" />
                                        <span>{formattedDate}</span>
                                    </span>
                                )}
                                {event.location && (
                                    <span className="inline-flex items-center gap-1.5 truncate max-w-xs">
                                        <MapPin className="w-3.5 h-3.5 text-rose-300/80 shrink-0" />
                                        <span className="truncate">{event.location}</span>
                                    </span>
                                )}
                                {!formattedDate && !event.location && (
                                    <span className="text-stone-400 max-w-xl">
                                        Personalizá el diseño, Spotify, regalos, playlist del DJ, trivia y proyección en vivo del salón.
                                    </span>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Right: Primary Actions */}
                    <div className="flex flex-wrap items-center gap-2.5 shrink-0">
                        <button
                            type="button"
                            onClick={() => isEventActive && setIsSettingsOpen(true)}
                            disabled={!isEventActive}
                            title={!isEventActive ? 'Evento finalizado: solo lectura' : 'Personalizar invitación, música, regalos y diseño'}
                            className="px-5 py-3 bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 disabled:opacity-45 disabled:cursor-not-allowed text-[#1B1015] font-bold text-xs rounded-xl shadow-lg shadow-black/30 transition-all active:scale-[0.98] flex items-center gap-2 cursor-pointer"
                        >
                            <Settings className="w-4 h-4" />
                            <span>Configurar Invitación</span>
                        </button>

                        {onOpenWhatsAppModal && event.has_digital_invitation && (
                            <button
                                type="button"
                                onClick={onOpenWhatsAppModal}
                                disabled={!isEventActive}
                                title="Enviar la invitación web personalizada a los invitados por WhatsApp (incluye el enlace único de confirmación de cada invitado)"
                                className="px-4 py-3 bg-gradient-to-r from-emerald-600 to-green-600 hover:from-emerald-500 hover:to-green-500 disabled:opacity-45 disabled:cursor-not-allowed text-white font-bold text-xs rounded-xl shadow-lg shadow-emerald-950/30 transition-all active:scale-[0.98] flex items-center gap-2 cursor-pointer"
                            >
                                <Send className="w-4 h-4" />
                                <span>Enviar a Invitados{pendingSendCount > 0 ? ` (${pendingSendCount})` : ''}</span>
                            </button>
                        )}

                        <a
                            href={publicInvitationUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="px-4 py-3 bg-white/[0.08] hover:bg-white/[0.14] text-white font-semibold text-xs rounded-xl border border-white/15 backdrop-blur-sm transition-all flex items-center gap-2"
                        >
                            <Eye className="w-4 h-4 text-amber-200" />
                            <span>Ver Invitación Web</span>
                            <ExternalLink className="w-3.5 h-3.5 text-stone-400" />
                        </a>
                    </div>
                </div>

                {/* Live Summary Strip */}
                <div className="relative z-10 border-t border-white/10 bg-black/20 px-6 sm:px-8 py-3 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                    <div className="flex items-center gap-2.5">
                        <span className={`w-2 h-2 rounded-full shrink-0 ${hasSpotify ? 'bg-emerald-400' : 'bg-stone-500'}`} />
                        <span className="text-stone-400">Canciones DJ:</span>
                        <strong className="text-white font-semibold">{songsCount}</strong>
                    </div>
                    <div className="flex items-center gap-2.5">
                        <span className={`w-2 h-2 rounded-full shrink-0 ${hasGifts ? 'bg-rose-400' : 'bg-stone-500'}`} />
                        <span className="text-stone-400">Regalos:</span>
                        <strong className="text-white font-semibold">{hasGifts ? 'Listo' : 'Pendiente'}</strong>
                    </div>
                    <div className="flex items-center gap-2.5">
                        <span className="w-2 h-2 rounded-full shrink-0 bg-amber-300" />
                        <span className="text-stone-400">Dedicatorias:</span>
                        <strong className="text-white font-semibold">{dedicationsCount}</strong>
                    </div>
                    <div className="flex items-center gap-2.5">
                        <span className="w-2 h-2 rounded-full shrink-0 bg-violet-400" />
                        <span className="text-stone-400">Jugadores trivia:</span>
                        <strong className="text-white font-semibold">{triviaCount}</strong>
                    </div>
                </div>
            </div>

            {/* 4 CORE INTERACTIVE MODULE CARDS — Spacious 2x2 Editorial Grid */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-5">

                {/* 1. SPOTIFY & MUSIC SUGGESTIONS */}
                <div className="group p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm hover:shadow-md hover:border-emerald-300/70 dark:hover:border-emerald-800/60 transition-all flex flex-col justify-between gap-5">
                    <div className="space-y-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-3.5">
                                <div className="w-12 h-12 rounded-2xl bg-emerald-500/10 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 flex items-center justify-center shrink-0">
                                    <Disc className="w-6 h-6 animate-spin-slow" />
                                </div>
                                <div>
                                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 leading-snug">
                                        Música & Playlist del DJ
                                    </h3>
                                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                                        Temas sugeridos por los invitados
                                    </p>
                                </div>
                            </div>

                            <span className={`px-2.5 py-1 rounded-full text-[10px] font-bold shrink-0 border ${
                                hasSpotify
                                    ? 'bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800/60'
                                    : 'bg-stone-100 dark:bg-zinc-800/80 text-stone-500 dark:text-zinc-400 border-stone-200 dark:border-zinc-700'
                            }`}>
                                {hasSpotify ? 'Spotify activo' : 'Sin Spotify'}
                            </span>
                        </div>

                        <div className="flex items-baseline gap-2.5">
                            <span className="font-serif-luxury text-3xl font-semibold text-stone-900 dark:text-white leading-none">
                                {songsCount}
                            </span>
                            <span className="text-xs text-stone-500 dark:text-zinc-400">
                                {songsCount === 1 ? 'canción pedida para la fiesta' : 'canciones pedidas para la fiesta'}
                            </span>
                        </div>

                        {spotifyMeta ? (
                            <div className="flex items-center gap-3 p-2.5 rounded-2xl bg-stone-50 dark:bg-zinc-900/80 border border-stone-200/70 dark:border-zinc-800">
                                {spotifyMeta.image ? (
                                    <img src={spotifyMeta.image} alt="" className="w-10 h-10 rounded-xl object-cover shrink-0 shadow-sm" />
                                ) : (
                                    <div className="w-10 h-10 rounded-xl bg-emerald-500/15 flex items-center justify-center shrink-0">
                                        <Disc className="w-5 h-5 text-emerald-500 animate-spin-slow" />
                                    </div>
                                )}
                                <div className="min-w-0 flex-1">
                                    <div className="text-[10px] font-semibold uppercase tracking-wider text-emerald-600 dark:text-emerald-400">
                                        Playlist / Tema de la invitación
                                    </div>
                                    <div className="text-xs font-bold text-stone-900 dark:text-white truncate">{spotifyMeta.title}</div>
                                    {spotifyMeta.artist && (
                                        <div className="text-[11px] text-stone-500 dark:text-zinc-400 truncate">{spotifyMeta.artist}</div>
                                    )}
                                </div>
                            </div>
                        ) : (
                            <p className="text-xs text-stone-500 dark:text-zinc-400 leading-relaxed">
                                {hasSpotify
                                    ? 'Tenés un enlace de Spotify vinculado a la invitación. Los invitados también pueden sugerir temas para el DJ.'
                                    : 'Vinculá una canción o playlist de Spotify desde la configuración para ambientar la invitación.'}
                            </p>
                        )}
                    </div>

                    <div className="pt-4 border-t border-stone-100 dark:border-zinc-800/80 flex items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setIsSongsOpen(true)}
                            className="flex-1 py-2.5 px-4 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl shadow-sm transition-all flex items-center justify-center gap-2 cursor-pointer"
                        >
                            <Music className="w-4 h-4" />
                            <span>Ver Lista para el DJ ({songsCount})</span>
                        </button>
                    </div>
                </div>

                {/* 2. GIFTS & CBU/ALIAS */}
                <div className="group p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm hover:shadow-md hover:border-rose-300/70 dark:hover:border-rose-800/60 transition-all flex flex-col justify-between gap-5">
                    <div className="space-y-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-3.5">
                                <div className="w-12 h-12 rounded-2xl bg-rose-500/10 dark:bg-rose-500/15 text-rose-600 dark:text-rose-400 border border-rose-500/20 flex items-center justify-center shrink-0">
                                    <Gift className="w-6 h-6" />
                                </div>
                                <div>
                                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 leading-snug">
                                        Regalos & Transferencias
                                    </h3>
                                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                                        Datos bancarios y mesa de regalos
                                    </p>
                                </div>
                            </div>

                            <span className={`px-2.5 py-1 rounded-full text-[10px] font-bold shrink-0 border ${
                                hasGifts
                                    ? 'bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-800/60'
                                    : 'bg-stone-100 dark:bg-zinc-800/80 text-stone-500 dark:text-zinc-400 border-stone-200 dark:border-zinc-700'
                            }`}>
                                {hasGifts ? 'Configurado' : 'Pendiente'}
                            </span>
                        </div>

                        {hasGifts ? (
                            <div className="p-3.5 rounded-2xl bg-gradient-to-br from-rose-50/70 to-amber-50/40 dark:from-rose-950/25 dark:to-amber-950/15 border border-rose-200/60 dark:border-rose-900/40 space-y-2">
                                {event.gift_settings?.alias && (
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="text-[10px] font-semibold uppercase tracking-wider text-rose-600/80 dark:text-rose-400">
                                                Alias activo
                                            </div>
                                            <div className="text-sm font-bold text-stone-900 dark:text-white truncate font-mono">
                                                {event.gift_settings.alias}
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => handleCopy(event.gift_settings.alias, 'gift_alias', '¡Alias copiado!')}
                                            className="px-2.5 py-1.5 rounded-lg bg-white dark:bg-zinc-800 border border-rose-200/80 dark:border-zinc-700 text-[11px] font-semibold text-stone-700 dark:text-zinc-200 hover:bg-rose-50 dark:hover:bg-zinc-700 flex items-center gap-1 shrink-0 cursor-pointer"
                                        >
                                            {copiedUrl === 'gift_alias' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                            <span>{copiedUrl === 'gift_alias' ? 'Copiado' : 'Copiar'}</span>
                                        </button>
                                    </div>
                                )}
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-stone-600 dark:text-zinc-400">
                                    {event.gift_settings?.bank_name && <span>Banco: <strong className="text-stone-800 dark:text-zinc-200">{event.gift_settings.bank_name}</strong></span>}
                                    {event.gift_settings?.cbu && <span>CBU cargado</span>}
                                    {customGiftsCount > 0 && <span>{customGiftsCount} regalos sugeridos</span>}
                                </div>
                            </div>
                        ) : (
                            <p className="text-xs text-stone-500 dark:text-zinc-400 leading-relaxed">
                                Cargá tu Alias, CBU/CVU o mesa de regalos para que los invitados puedan copiar los datos con un solo toque y transferir sin comisiones.
                            </p>
                        )}
                    </div>

                    <div className="pt-4 border-t border-stone-100 dark:border-zinc-800/80 flex items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => isEventActive && setIsSettingsOpen(true)}
                            disabled={!isEventActive}
                            className="flex-1 py-2.5 px-4 bg-rose-50 hover:bg-rose-100 dark:bg-rose-950/40 dark:hover:bg-rose-950/70 disabled:opacity-45 disabled:cursor-not-allowed text-rose-700 dark:text-rose-300 font-semibold text-xs rounded-xl border border-rose-200/80 dark:border-rose-800/50 transition-all flex items-center justify-center gap-2 cursor-pointer"
                        >
                            <Gift className="w-4 h-4 text-rose-500" />
                            <span>{hasGifts ? 'Editar Datos Bancarios' : 'Configurar Regalos & CBU'}</span>
                        </button>
                    </div>
                </div>

                {/* 3. LIVE PROJECTION & DEDICATIONS */}
                <div className="group p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm hover:shadow-md hover:border-amber-300/70 dark:hover:border-amber-800/60 transition-all flex flex-col justify-between gap-5">
                    <div className="space-y-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-3.5">
                                <div className="w-12 h-12 rounded-2xl bg-amber-500/10 dark:bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/20 flex items-center justify-center shrink-0">
                                    <Tv className="w-6 h-6" />
                                </div>
                                <div>
                                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 leading-snug">
                                        Pantalla Gigante & Dedicatorias
                                    </h3>
                                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                                        Fotos, mensajes y transmisión en vivo en el salón
                                    </p>
                                </div>
                            </div>

                            <span className="px-2.5 py-1 rounded-full text-[10px] font-bold shrink-0 bg-amber-50 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800/60">
                                Modo Proyector
                            </span>
                        </div>

                        <div className="flex items-baseline gap-2.5">
                            <span className="font-serif-luxury text-3xl font-semibold text-stone-900 dark:text-white leading-none">
                                {dedicationsCount}
                            </span>
                            <span className="text-xs text-stone-500 dark:text-zinc-400">
                                {dedicationsCount === 1 ? 'dedicatoria recibida (fotos y videos)' : 'dedicatorias recibidas (fotos y videos)'}
                            </span>
                        </div>

                        {/* Live Camera Broadcast Sub-bar */}
                        <div className="p-3 rounded-2xl bg-rose-50/70 dark:bg-rose-950/25 border border-rose-200/70 dark:border-rose-900/40 flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2 min-w-0">
                                <Radio className="w-4 h-4 text-rose-500 animate-pulse shrink-0" />
                                <span className="text-xs font-semibold text-rose-900 dark:text-rose-200 truncate">
                                    Cámara en vivo al proyector
                                </span>
                            </div>
                            <div className="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setIsLiveCameraModalOpen(true)}
                                    className="py-1.5 px-3 bg-gradient-to-r from-rose-600 to-amber-600 hover:from-rose-700 hover:to-amber-700 text-white font-semibold text-[11px] rounded-lg shadow-sm transition-all flex items-center gap-1.5 cursor-pointer"
                                    title="Abrir código QR para transmitir desde el celular"
                                >
                                    <QrCode className="w-3.5 h-3.5" />
                                    <span>QR Cámara</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => handleCopy(liveBroadcastUrl, 'live_camera')}
                                    className="py-1.5 px-2.5 bg-white dark:bg-zinc-800 hover:bg-stone-100 dark:hover:bg-zinc-700 text-stone-700 dark:text-zinc-200 font-semibold text-[11px] rounded-lg border border-rose-200/80 dark:border-zinc-700 transition-all flex items-center gap-1 cursor-pointer"
                                    title="Copiar enlace de la cámara"
                                >
                                    {copiedUrl === 'live_camera' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                    <span>{copiedUrl === 'live_camera' ? 'Copiado' : 'Copiar'}</span>
                                </button>
                                <a
                                    href={`https://api.whatsapp.com/send?text=${encodeURIComponent(`🔴 Enlace para transmitir en vivo a la pantalla gigante:\n${liveBroadcastUrl}`)}`}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="p-1.5 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg shadow-sm flex items-center justify-center transition-all"
                                    title="Enviar link al WhatsApp del camarógrafo o anfitrión"
                                >
                                    <Share2 className="w-3.5 h-3.5" />
                                </a>
                            </div>
                        </div>
                    </div>

                    <div className="pt-4 border-t border-stone-100 dark:border-zinc-800/80 flex items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setIsDedicationsOpen(true)}
                            className="flex-1 py-2.5 px-4 bg-stone-100 hover:bg-stone-200/80 dark:bg-zinc-800 dark:hover:bg-zinc-700 text-stone-800 dark:text-zinc-100 font-semibold text-xs rounded-xl transition-all cursor-pointer"
                        >
                            Moderar ({dedicationsCount})
                        </button>

                        <a
                            href={projectionUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="flex-1 py-2.5 px-4 bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 text-zinc-950 font-bold text-xs rounded-xl transition-all shadow-sm flex items-center justify-center gap-1.5"
                            title="Abrir en pantalla completa en el salón"
                        >
                            <Tv className="w-4 h-4" />
                            <span>Abrir Proyector F11</span>
                        </a>
                    </div>
                </div>

                {/* 4. TRIVIA & PODIO DE GANADORES */}
                <div className="group p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm hover:shadow-md hover:border-violet-300/70 dark:hover:border-violet-800/60 transition-all flex flex-col justify-between gap-5">
                    <div className="space-y-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-center gap-3.5">
                                <div className="w-12 h-12 rounded-2xl bg-violet-500/10 dark:bg-violet-500/15 text-violet-600 dark:text-violet-400 border border-violet-500/20 flex items-center justify-center shrink-0">
                                    <Trophy className="w-6 h-6" />
                                </div>
                                <div>
                                    <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 leading-snug">
                                        Trivia & Podio en Vivo
                                    </h3>
                                    <p className="text-xs text-stone-500 dark:text-zinc-400">
                                        Juego interactivo sobre los anfitriones
                                    </p>
                                </div>
                            </div>

                            <span className="px-2.5 py-1 rounded-full text-[10px] font-bold shrink-0 bg-violet-50 dark:bg-violet-950/50 text-violet-700 dark:text-violet-300 border border-violet-200 dark:border-violet-800/60">
                                Podio en Vivo
                            </span>
                        </div>

                        <div className="flex items-baseline gap-2.5">
                            <span className="font-serif-luxury text-3xl font-semibold text-stone-900 dark:text-white leading-none">
                                {triviaCount}
                            </span>
                            <span className="text-xs text-stone-500 dark:text-zinc-400">
                                {triviaCount === 1 ? 'invitado ya participó' : 'invitados ya participaron'}
                            </span>
                        </div>

                        <p className="text-xs text-stone-500 dark:text-zinc-400 leading-relaxed">
                            Los invitados responden preguntas divertidas desde la invitación y el ranking con los ganadores se puede proyectar en pantalla gigante durante la fiesta.
                        </p>
                    </div>

                    <div className="pt-4 border-t border-stone-100 dark:border-zinc-800/80 flex items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setIsTriviaOpen(true)}
                            className="flex-1 py-2.5 px-4 bg-violet-50 hover:bg-violet-100 dark:bg-violet-950/40 dark:hover:bg-violet-950/70 text-violet-700 dark:text-violet-300 font-semibold text-xs rounded-xl border border-violet-200/80 dark:border-violet-800/50 transition-all flex items-center justify-center gap-2 cursor-pointer"
                        >
                            <Trophy className="w-4 h-4 text-violet-500" />
                            <span>Ver Podio & Ranking ({triviaCount})</span>
                        </button>
                    </div>
                </div>
            </div>

            {/* DIRECT LINKS & ACCESS MANAGER */}
            <div className="p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm space-y-5">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl bg-stone-100 dark:bg-zinc-800/90 text-stone-600 dark:text-amber-300 border border-stone-200/80 dark:border-zinc-700 flex items-center justify-center shrink-0">
                            <Link2 className="w-5 h-5" />
                        </div>
                        <div>
                            <h3 className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100">
                                Enlaces Directos del Evento
                            </h3>
                            <p className="text-xs text-stone-500 dark:text-zinc-400">
                                Copiá, abrí o compartí los accesos rápidos para invitados y el equipo técnico del salón.
                            </p>
                        </div>
                    </div>

                    {event.public_code && (
                        <span className="self-start sm:self-center px-3 py-1 rounded-full bg-stone-100 dark:bg-zinc-800 border border-stone-200 dark:border-zinc-700 text-[11px] font-mono text-stone-600 dark:text-zinc-300">
                            /{event.public_code}
                        </span>
                    )}
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5">
                    {/* Public Invitation Link */}
                    <div className="p-4 rounded-2xl bg-stone-50/80 dark:bg-zinc-900/60 border border-stone-200/80 dark:border-zinc-800 flex flex-col justify-between gap-3.5 hover:border-rose-300/70 dark:hover:border-rose-900/60 transition-colors">
                        <div className="space-y-1.5">
                            <div className="flex items-center gap-2">
                                <span className="w-2 h-2 rounded-full bg-rose-500" />
                                <span className="text-[10px] font-bold uppercase tracking-wider text-rose-600 dark:text-rose-400">
                                    Invitación Web (Vista General)
                                </span>
                            </div>
                            <p className="text-[11px] text-stone-500 dark:text-zinc-400">
                                Vista pública sin confirmación. Para confirmar, cada invitado recibe su link único al enviar por WhatsApp o desde el listado.
                            </p>
                            <div className="text-[11px] font-mono text-stone-700 dark:text-zinc-300 bg-white dark:bg-zinc-950/70 px-2.5 py-1.5 rounded-lg border border-stone-200/70 dark:border-zinc-800 truncate">
                                {publicInvitationUrl}
                            </div>
                        </div>
                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => handleCopy(publicInvitationUrl, 'invitation')}
                                className="flex-1 py-2 px-3 bg-white dark:bg-zinc-800 border border-stone-200 dark:border-zinc-700 rounded-xl text-xs font-semibold text-stone-700 dark:text-zinc-100 flex items-center justify-center gap-1.5 hover:bg-stone-100 dark:hover:bg-zinc-700 transition-colors cursor-pointer"
                            >
                                {copiedUrl === 'invitation' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                <span>{copiedUrl === 'invitation' ? 'Copiado' : 'Copiar'}</span>
                            </button>
                            <a
                                href={publicInvitationUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="p-2 bg-stone-200/70 dark:bg-zinc-800 rounded-xl text-stone-700 dark:text-zinc-200 hover:bg-stone-300/70 dark:hover:bg-zinc-700 transition-colors"
                                title="Abrir invitación web"
                            >
                                <ExternalLink className="w-4 h-4" />
                            </a>
                        </div>
                    </div>

                    {/* Live Projection Screen Link */}
                    <div className="p-4 rounded-2xl bg-stone-50/80 dark:bg-zinc-900/60 border border-stone-200/80 dark:border-zinc-800 flex flex-col justify-between gap-3.5 hover:border-amber-300/70 dark:hover:border-amber-900/60 transition-colors">
                        <div className="space-y-1.5">
                            <div className="flex items-center gap-2">
                                <span className="w-2 h-2 rounded-full bg-amber-500" />
                                <span className="text-[10px] font-bold uppercase tracking-wider text-amber-600 dark:text-amber-400">
                                    Pantalla Proyector
                                </span>
                            </div>
                            <p className="text-[11px] text-stone-500 dark:text-zinc-400">
                                Abrir en pantalla completa (F11) en el salón
                            </p>
                            <div className="text-[11px] font-mono text-stone-700 dark:text-zinc-300 bg-white dark:bg-zinc-950/70 px-2.5 py-1.5 rounded-lg border border-stone-200/70 dark:border-zinc-800 truncate">
                                {projectionUrl}
                            </div>
                        </div>
                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => handleCopy(projectionUrl, 'projection')}
                                className="flex-1 py-2 px-3 bg-white dark:bg-zinc-800 border border-stone-200 dark:border-zinc-700 rounded-xl text-xs font-semibold text-stone-700 dark:text-zinc-100 flex items-center justify-center gap-1.5 hover:bg-stone-100 dark:hover:bg-zinc-700 transition-colors cursor-pointer"
                            >
                                {copiedUrl === 'projection' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                <span>{copiedUrl === 'projection' ? 'Copiado' : 'Copiar'}</span>
                            </button>
                            <a
                                href={projectionUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="p-2 bg-stone-200/70 dark:bg-zinc-800 rounded-xl text-stone-700 dark:text-zinc-200 hover:bg-stone-300/70 dark:hover:bg-zinc-700 transition-colors"
                                title="Abrir pantalla proyector"
                            >
                                <ExternalLink className="w-4 h-4" />
                            </a>
                        </div>
                    </div>

                    {/* Live Mobile Camera Broadcast Link */}
                    <div className="p-4 rounded-2xl bg-rose-50/50 dark:bg-rose-950/20 border border-rose-200/80 dark:border-rose-900/50 flex flex-col justify-between gap-3.5 hover:border-rose-400/80 transition-colors">
                        <div className="space-y-1.5">
                            <div className="flex items-center gap-1.5">
                                <Radio className="w-3 h-3 text-rose-500 animate-pulse" />
                                <span className="text-[10px] font-bold uppercase tracking-wider text-rose-600 dark:text-rose-400">
                                    Cámara en Vivo
                                </span>
                            </div>
                            <p className="text-[11px] text-stone-500 dark:text-zinc-400">
                                Para que el fotógrafo o planner transmita desde el celular
                            </p>
                            <div className="text-[11px] font-mono text-stone-700 dark:text-zinc-300 bg-white dark:bg-zinc-950/70 px-2.5 py-1.5 rounded-lg border border-rose-200/60 dark:border-rose-900/40 truncate">
                                {liveBroadcastUrl}
                            </div>
                        </div>
                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => handleCopy(liveBroadcastUrl, 'live_camera_link')}
                                className="flex-1 py-2 px-3 bg-white dark:bg-zinc-800 border border-rose-200 dark:border-zinc-700 rounded-xl text-xs font-semibold text-stone-700 dark:text-zinc-100 flex items-center justify-center gap-1.5 hover:bg-rose-50 dark:hover:bg-zinc-700 transition-colors cursor-pointer"
                            >
                                {copiedUrl === 'live_camera_link' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                <span>{copiedUrl === 'live_camera_link' ? 'Copiado' : 'Copiar'}</span>
                            </button>
                            <a
                                href={liveBroadcastUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="p-2 bg-rose-600 text-white rounded-xl hover:bg-rose-700 shadow-sm transition-colors"
                                title="Abrir cámara en vivo"
                            >
                                <ExternalLink className="w-4 h-4" />
                            </a>
                        </div>
                    </div>

                    {/* Guest Dedication Upload Link */}
                    <div className="p-4 rounded-2xl bg-stone-50/80 dark:bg-zinc-900/60 border border-stone-200/80 dark:border-zinc-800 flex flex-col justify-between gap-3.5 hover:border-emerald-300/70 dark:hover:border-emerald-900/60 transition-colors">
                        <div className="space-y-1.5">
                            <div className="flex items-center gap-2">
                                <span className="w-2 h-2 rounded-full bg-emerald-500" />
                                <span className="text-[10px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400">
                                    Subir Dedicatorias
                                </span>
                            </div>
                            <p className="text-[11px] text-stone-500 dark:text-zinc-400">
                                Ideal para imprimir en códigos QR sobre las mesas
                            </p>
                            <div className="text-[11px] font-mono text-stone-700 dark:text-zinc-300 bg-white dark:bg-zinc-950/70 px-2.5 py-1.5 rounded-lg border border-stone-200/70 dark:border-zinc-800 truncate">
                                {dedicationUploadUrl}
                            </div>
                        </div>
                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => handleCopy(dedicationUploadUrl, 'dedication')}
                                className="flex-1 py-2 px-3 bg-white dark:bg-zinc-800 border border-stone-200 dark:border-zinc-700 rounded-xl text-xs font-semibold text-stone-700 dark:text-zinc-100 flex items-center justify-center gap-1.5 hover:bg-stone-100 dark:hover:bg-zinc-700 transition-colors cursor-pointer"
                            >
                                {copiedUrl === 'dedication' ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
                                <span>{copiedUrl === 'dedication' ? 'Copiado' : 'Copiar'}</span>
                            </button>
                            <a
                                href={dedicationUploadUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="p-2 bg-stone-200/70 dark:bg-zinc-800 rounded-xl text-stone-700 dark:text-zinc-200 hover:bg-stone-300/70 dark:hover:bg-zinc-700 transition-colors"
                                title="Abrir carga de dedicatorias"
                            >
                                <ExternalLink className="w-4 h-4" />
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            {/* Modals */}
            {isSettingsOpen && (
                <EventInvitationSettingsModal
                    event={event}
                    onClose={() => setIsSettingsOpen(false)}
                    onUpdated={(updated) => {
                        if (onUpdateEvent) onUpdateEvent(updated);
                        fetchCounts();
                    }}
                />
            )}

            {isSongsOpen && (
                <EventSongSuggestionsModal
                    event={event}
                    onClose={() => setIsSongsOpen(false)}
                />
            )}

            {isDedicationsOpen && (
                <EventDedicationsManagerModal
                    event={event}
                    onClose={() => {
                        setIsDedicationsOpen(false);
                        fetchCounts();
                    }}
                />
            )}

            {isTriviaOpen && (
                <EventTriviaLeaderboardModal
                    event={event}
                    onClose={() => {
                        setIsTriviaOpen(false);
                        fetchCounts();
                    }}
                />
            )}

            {/* LIVE CAMERA QR MODAL FOR ORGANIZER */}
            {isLiveCameraModalOpen && (
                <div className="fixed inset-0 z-50 bg-black/75 backdrop-blur-md flex items-center justify-center p-4 animate-fade-in">
                    <div className="bg-[#FFFDFB] dark:bg-[#151012] border border-stone-200 dark:border-amber-200/20 rounded-3xl overflow-hidden max-w-md w-full shadow-2xl relative">
                        <div className="h-1.5 w-full bg-gradient-to-r from-[#2B1820] via-rose-500 to-amber-400" />

                        <div className="p-6 sm:p-7 text-center space-y-5 relative">
                            <button
                                type="button"
                                onClick={() => setIsLiveCameraModalOpen(false)}
                                className="absolute top-4 right-4 p-2 rounded-xl text-stone-400 hover:text-stone-900 dark:hover:text-white hover:bg-stone-100 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                                aria-label="Cerrar"
                            >
                                <X className="w-5 h-5" />
                            </button>

                            <div className="space-y-1.5 pt-1">
                                <span className="text-[10px] font-bold uppercase tracking-[0.2em] text-rose-600 dark:text-rose-400 flex items-center justify-center gap-1.5">
                                    <Radio className="w-3.5 h-3.5 animate-pulse" />
                                    Transmisión en Vivo al Proyector
                                </span>
                                <h3 className="font-serif-luxury text-2xl font-semibold text-stone-900 dark:text-white">
                                    Transmitir Cámara en Vivo
                                </h3>
                                <p className="text-xs text-stone-600 dark:text-zinc-400 leading-relaxed">
                                    Escaneá este código QR con tu celular o envialo por WhatsApp al fotógrafo para transmitir directo a la pantalla gigante.
                                </p>
                            </div>

                            <div className="p-4 bg-white rounded-3xl inline-block shadow-xl border-2 border-amber-300/70 ring-4 ring-rose-500/10">
                                <img
                                    src={`https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=${encodeURIComponent(liveBroadcastUrl)}`}
                                    alt="QR para transmitir en vivo"
                                    className="w-56 h-56 mx-auto rounded-xl"
                                />
                            </div>

                            <div className="p-4 bg-stone-50 dark:bg-zinc-900/70 rounded-2xl border border-stone-200/80 dark:border-zinc-800 text-left text-xs space-y-2">
                                <div className="font-bold text-rose-600 dark:text-rose-400 flex items-center gap-1.5">
                                    <Sparkles className="w-3.5 h-3.5" />
                                    <span>¿Cómo funciona en el salón?</span>
                                </div>
                                <ol className="text-[11px] text-stone-600 dark:text-zinc-300 list-decimal list-inside space-y-1 leading-relaxed">
                                    <li>Escaneás este QR y abrís la cámara en el teléfono.</li>
                                    <li>Tocás <strong>"Iniciar En Vivo al Proyector"</strong>.</li>
                                    <li>La pantalla gigante <strong>cambia sola para mostrar el video en vivo</strong>.</li>
                                    <li>Al tocar <strong>"Detener Transmisión"</strong>, vuelve automáticamente a las fotos y dedicatorias.</li>
                                </ol>
                            </div>

                            <div className="flex flex-col sm:flex-row items-center gap-2.5 pt-1">
                                <a
                                    href={`https://api.whatsapp.com/send?text=${encodeURIComponent(`🔴 Enlace para transmitir en vivo a la pantalla gigante:\n${liveBroadcastUrl}`)}`}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="w-full sm:flex-1 py-3 px-4 bg-emerald-600 hover:bg-emerald-500 text-white font-semibold text-xs rounded-xl shadow-md flex items-center justify-center gap-2 transition-all active:scale-[0.98] cursor-pointer"
                                >
                                    <Share2 className="w-4 h-4" />
                                    <span>Enviar por WhatsApp</span>
                                </a>
                                <button
                                    type="button"
                                    onClick={() => handleCopy(liveBroadcastUrl, 'live_camera_modal')}
                                    className="w-full sm:w-auto py-3 px-4 bg-stone-100 dark:bg-zinc-800 hover:bg-stone-200 dark:hover:bg-zinc-700 text-stone-800 dark:text-zinc-200 font-semibold text-xs rounded-xl border border-stone-200 dark:border-zinc-700 flex items-center justify-center gap-1.5 transition-colors cursor-pointer"
                                >
                                    {copiedUrl === 'live_camera_modal' ? <Check className="w-4 h-4 text-emerald-500" /> : <Copy className="w-4 h-4" />}
                                    <span>{copiedUrl === 'live_camera_modal' ? '¡Copiado!' : 'Copiar Link'}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
