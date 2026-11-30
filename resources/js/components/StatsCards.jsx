import React from 'react';
import { Users, CheckCircle2, XCircle, Clock, Ticket, QrCode, Utensils, Send, Calendar, Heart, Sparkles } from 'lucide-react';

// aaaa-mm-dd from the API (optionally with time) -> local Date at midnight
const parseDay = (raw) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw || '');
    return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
};

const daysFromToday = (date) => {
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    return Math.round((date.getTime() - today.getTime()) / 86400000);
};

const formatDay = (date) => date.toLocaleDateString('es-ES', { day: 'numeric', month: 'long' });

// "151 adultos · 13 niños" (only the groups that have people)
const composition = (adults, youth, children) => {
    const parts = [
        adults ? `${adults} ${adults === 1 ? 'adulto' : 'adultos'}` : null,
        youth ? `${youth} ${youth === 1 ? 'joven' : 'jóvenes'}` : null,
        children ? `${children} ${children === 1 ? 'niño' : 'niños'}` : null,
    ].filter(Boolean);
    return parts.length ? parts.join(' · ') : 'Sin personas';
};

/**
 * Dashboard metrics. Before the event day the banner follows the RSVP (confirmations progress and
 * deadline); from the event day on it follows the door (check-in progress, live with the app).
 */
export default function StatsCards({ stats, event }) {
    const total = stats?.total_guests || 0;
    const confirmed = stats?.confirmed_guests || 0;
    const confirmedPasses = stats?.confirmed_passes || 0;
    const declined = stats?.declined_guests || 0;
    const pending = stats?.pending_guests || 0;
    const sent = stats?.messages_sent || 0;

    const attendedGuests = stats?.attended_guests || 0;
    const attendedPasses = stats?.attended_passes || 0;
    const pendingArrival = stats?.pending_arrival ?? Math.max(0, confirmed - attendedGuests);

    const totalAdults = stats?.total_adults || 0;
    const totalYouth = stats?.total_youth || 0;
    const totalChildren = stats?.total_children || 0;
    const confAdults = stats?.confirmed_adults || 0;
    const confYouth = stats?.confirmed_youth || 0;
    const confChildren = stats?.confirmed_children || 0;

    const dietarySummary = stats?.dietary_summary || { total: 0, lactose: 0, celiac: 0, vegan: 0, list: [] };

    // Which phase the event is in
    const eventDay = parseDay(event?.event_date);
    const daysToEvent = eventDay ? daysFromToday(eventDay) : null;
    const isReceptionPhase = daysToEvent !== null && daysToEvent <= 0; // event day or later
    const isPastEvent = daysToEvent !== null && daysToEvent < 0;

    const deadline = parseDay(event?.rsvp_deadline_effective);
    const daysToDeadline = deadline ? daysFromToday(deadline) : null;

    const responded = confirmed + declined;
    const respondedPercent = total > 0 ? Math.round((responded / total) * 100) : 0;
    const confirmedPercent = total > 0 ? (confirmed / total) * 100 : 0;
    const declinedPercent = total > 0 ? (declined / total) * 100 : 0;
    const attendedPercent = confirmed > 0 ? Math.min(100, Math.round((attendedGuests / confirmed) * 100)) : 0;

    const eventDisplayName = event?.couple_names || event?.title || null;

    const cards = [
        {
            title: 'Total Invitaciones',
            value: total,
            subtitle: composition(totalAdults, totalYouth, totalChildren),
            icon: Users,
            accentBar: 'from-slate-500 to-indigo-400',
            iconBg: 'bg-indigo-500/10 dark:bg-indigo-500/15 border-indigo-500/20',
            textColor: 'text-indigo-600 dark:text-indigo-400',
            hoverBorder: 'hover:border-indigo-300/80 dark:hover:border-indigo-800/70',
        },
        {
            title: 'Asistencia Confirmada',
            value: confirmed,
            subtitle: `${confirmedPasses} ${confirmedPasses === 1 ? 'persona' : 'personas'}: ${composition(confAdults, confYouth, confChildren)}`,
            icon: CheckCircle2,
            accentBar: 'from-emerald-500 to-teal-400',
            iconBg: 'bg-emerald-500/10 dark:bg-emerald-500/15 border-emerald-500/20',
            textColor: 'text-emerald-600 dark:text-emerald-400',
            hoverBorder: 'hover:border-emerald-300/80 dark:hover:border-emerald-800/70',
        },
        isReceptionPhase
            ? {
                title: 'Ingresaron (Check-In)',
                value: attendedGuests,
                subtitle: `${pendingArrival} ${isPastEvent ? 'no llegaron' : 'pendientes de llegada'}`,
                icon: Ticket,
                accentBar: 'from-violet-500 to-fuchsia-400',
                iconBg: 'bg-violet-500/10 dark:bg-violet-500/15 border-violet-500/20',
                textColor: 'text-violet-600 dark:text-violet-400',
                hoverBorder: 'hover:border-violet-300/80 dark:hover:border-violet-800/70',
            }
            : {
                title: 'Invitaciones Enviadas',
                value: sent,
                subtitle: sent >= total && total > 0 ? 'Todas enviadas por WhatsApp' : `${Math.max(0, total - sent)} sin enviar`,
                icon: Send,
                accentBar: 'from-violet-500 to-purple-400',
                iconBg: 'bg-violet-500/10 dark:bg-violet-500/15 border-violet-500/20',
                textColor: 'text-violet-600 dark:text-violet-400',
                hoverBorder: 'hover:border-violet-300/80 dark:hover:border-violet-800/70',
            },
        {
            title: 'Pendientes',
            value: pending,
            subtitle: isReceptionPhase ? 'No respondieron' : 'Esperando confirmación',
            icon: Clock,
            accentBar: 'from-amber-500 to-yellow-400',
            iconBg: 'bg-amber-500/10 dark:bg-amber-500/15 border-amber-500/20',
            textColor: 'text-amber-600 dark:text-amber-400',
            hoverBorder: 'hover:border-amber-300/80 dark:hover:border-amber-800/70',
        },
        {
            title: 'No Asistirán',
            value: declined,
            subtitle: 'Invitaciones declinadas',
            icon: XCircle,
            accentBar: 'from-rose-500 to-pink-400',
            iconBg: 'bg-rose-500/10 dark:bg-rose-500/15 border-rose-500/20',
            textColor: 'text-rose-600 dark:text-rose-400',
            hoverBorder: 'hover:border-rose-300/80 dark:hover:border-rose-800/70',
        },
    ];

    const deadlineText = !deadline
        ? null
        : daysToDeadline > 1 ? `Fecha límite: ${formatDay(deadline)} · faltan ${daysToDeadline} días`
        : daysToDeadline === 1 ? `Fecha límite: mañana (${formatDay(deadline)})`
        : daysToDeadline === 0 ? `Fecha límite: hoy (${formatDay(deadline)})`
        : `El plazo para confirmar venció el ${formatDay(deadline)}`;

    return (
        <div className="space-y-5 font-sans">
            {/* EDITORIAL PROGRESS HERO BANNER */}
            <div className="relative p-6 sm:p-7 rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                {/* Ambient champagne & rose glows */}
                <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-28 right-8 w-80 h-80 rounded-full bg-amber-400/10 blur-3xl" />
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="absolute -top-4 right-4 opacity-[0.04] pointer-events-none">
                    {isReceptionPhase
                        ? <QrCode className="w-60 h-60 text-emerald-300" />
                        : <Heart className="w-60 h-60 text-amber-200" />}
                </div>

                {isReceptionPhase ? (
                    <>
                        {/* EVENT DAY: door check-in progress (live with the app) */}
                        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-5 relative z-10 mb-5">
                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    {isPastEvent ? (
                                        <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[10px] font-semibold uppercase tracking-[0.18em] bg-white/10 text-stone-300 border border-white/15">
                                            Evento finalizado
                                        </span>
                                    ) : (
                                        <>
                                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[10px] font-semibold uppercase tracking-[0.18em] bg-emerald-500/15 text-emerald-300 border border-emerald-400/30">
                                                <span className="w-2 h-2 rounded-full bg-emerald-400 animate-ping" />
                                                Recepción en vivo
                                            </span>
                                            <span className="text-xs text-stone-300/80 font-medium">Sincronizado con la app</span>
                                        </>
                                    )}
                                    {eventDisplayName && (
                                        <span className="inline-flex items-center gap-1 text-xs text-amber-200/85 font-medium">
                                            <Sparkles className="w-3 h-3 text-amber-300/70" />
                                            {eventDisplayName}
                                        </span>
                                    )}
                                </div>
                                <h3 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight text-white">
                                    {isPastEvent ? 'Resumen de Ingreso al Evento' : 'Progreso de Ingreso al Evento'}
                                </h3>
                            </div>

                            <div className="flex items-center gap-5 bg-white/[0.06] backdrop-blur-sm px-5 py-3 rounded-2xl border border-amber-200/15 self-start lg:self-auto">
                                <div className="text-right">
                                    <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-emerald-300 leading-none">
                                        {attendedGuests} <span className="text-lg text-stone-400">/ {confirmed}</span>
                                    </div>
                                    <div className="text-[11px] text-stone-300/80 font-medium mt-1">Invitaciones acreditadas</div>
                                </div>
                                <div className="h-9 w-px bg-white/15" />
                                <div>
                                    <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-amber-300 leading-none">
                                        {pendingArrival}
                                    </div>
                                    <div className="text-[11px] text-stone-300/80 font-medium mt-1">{isPastEvent ? 'No llegaron' : 'Faltan llegar'}</div>
                                </div>
                            </div>
                        </div>

                        <div className="space-y-2.5 relative z-10">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs font-semibold">
                                <span className="text-stone-200 flex items-center gap-2">
                                    <Ticket className="w-4 h-4 text-emerald-400" />
                                    Ingresaron <strong className="text-white">{attendedGuests}</strong> invitaciones ({attendedPasses} {attendedPasses === 1 ? 'persona' : 'personas'})
                                </span>
                                <span className="text-emerald-300 font-bold text-sm">{attendedPercent}% ingresó</span>
                            </div>
                            <div className="h-3.5 w-full bg-black/40 rounded-full overflow-hidden p-0.5 border border-white/10">
                                <div
                                    className="h-full bg-gradient-to-r from-emerald-500 via-teal-400 to-emerald-300 rounded-full transition-all duration-500 shadow-lg shadow-emerald-500/40"
                                    style={{ width: `${attendedPercent}%` }}
                                />
                            </div>
                        </div>
                    </>
                ) : (
                    <>
                        {/* BEFORE THE EVENT: confirmations (RSVP) progress */}
                        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-5 relative z-10 mb-5">
                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[10px] font-semibold uppercase tracking-[0.18em] bg-amber-200/10 text-amber-200 border border-amber-200/25">
                                        <span className="w-1.5 h-1.5 rounded-full bg-rose-400" />
                                        Confirmaciones en curso
                                    </span>
                                    {daysToEvent !== null && (
                                        <span className="text-xs text-stone-300/85 font-medium">
                                            {daysToEvent === 1 ? 'El evento es mañana' : `Faltan ${daysToEvent} días para el evento`}
                                        </span>
                                    )}
                                    {eventDisplayName && (
                                        <span className="hidden sm:inline-flex items-center gap-1 text-xs text-amber-200/80 font-medium">
                                            · {eventDisplayName}
                                        </span>
                                    )}
                                </div>
                                <h3 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight text-white">
                                    Progreso de Confirmaciones
                                </h3>
                            </div>

                            <div className="flex items-center gap-5 bg-white/[0.06] backdrop-blur-sm px-5 py-3 rounded-2xl border border-amber-200/15 self-start lg:self-auto">
                                <div className="text-right">
                                    <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-emerald-300 leading-none">
                                        {confirmed} <span className="text-lg text-stone-400">/ {total}</span>
                                    </div>
                                    <div className="text-[11px] text-stone-300/80 font-medium mt-1">Confirmaron</div>
                                </div>
                                <div className="h-9 w-px bg-white/15" />
                                <div>
                                    <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-amber-300 leading-none">
                                        {pending}
                                    </div>
                                    <div className="text-[11px] text-stone-300/80 font-medium mt-1">Sin responder</div>
                                </div>
                            </div>
                        </div>

                        <div className="space-y-2.5 relative z-10">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs font-semibold">
                                <span className="text-stone-200 flex items-center gap-2">
                                    <CheckCircle2 className="w-4 h-4 text-emerald-400 shrink-0" />
                                    Respondieron <strong className="text-white">{responded}</strong> de {total} invitaciones · <strong className="text-amber-200">{confirmedPasses}</strong> {confirmedPasses === 1 ? 'persona confirmada' : 'personas confirmadas'}
                                </span>
                                <span className="text-emerald-300 font-bold text-sm">{respondedPercent}% respondió</span>
                            </div>

                            {/* Stacked bar: confirmed / declined / no answer */}
                            <div className="h-3.5 w-full bg-black/40 rounded-full overflow-hidden p-0.5 border border-white/10 flex gap-0.5">
                                {confirmedPercent > 0 && (
                                    <div
                                        className="h-full bg-gradient-to-r from-emerald-500 to-teal-400 rounded-full transition-all duration-500"
                                        style={{ width: `${confirmedPercent}%` }}
                                    />
                                )}
                                {declinedPercent > 0 && (
                                    <div
                                        className="h-full bg-gradient-to-r from-rose-500 to-rose-400 rounded-full transition-all duration-500"
                                        style={{ width: `${declinedPercent}%` }}
                                    />
                                )}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] font-medium text-stone-300/80 pt-0.5">
                                <div className="flex flex-wrap items-center gap-4">
                                    <span className="flex items-center gap-1.5"><span className="w-2 h-2 rounded-full bg-emerald-400" />Confirmaron <strong className="text-white">{confirmed}</strong></span>
                                    <span className="flex items-center gap-1.5"><span className="w-2 h-2 rounded-full bg-rose-400" />No asisten <strong className="text-white">{declined}</strong></span>
                                    <span className="flex items-center gap-1.5"><span className="w-2 h-2 rounded-full bg-stone-500" />Sin responder <strong className="text-white">{pending}</strong></span>
                                </div>
                                {deadlineText && (
                                    <span className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border ${
                                        daysToDeadline !== null && daysToDeadline <= 1
                                            ? 'bg-amber-500/15 border-amber-400/30 text-amber-200 font-semibold'
                                            : 'bg-white/[0.05] border-white/10 text-stone-300'
                                    }`}>
                                        <Calendar className="w-3 h-3" /> {deadlineText}
                                    </span>
                                )}
                            </div>
                        </div>
                    </>
                )}

                {/* Catering summary (both phases) */}
                {dietarySummary.total > 0 && (
                    <div className="mt-5 pt-4 border-t border-white/10 flex flex-wrap items-center justify-between gap-3 text-xs relative z-10">
                        <div className="flex items-center gap-2 text-stone-300 font-medium">
                            <Utensils className="w-4 h-4 text-amber-300 shrink-0" />
                            <span>
                                Resumen de Catering:{' '}
                                <strong className="text-white font-semibold">
                                    {dietarySummary.total} {dietarySummary.total === 1 ? 'persona tiene' : 'personas tienen'}
                                </strong>{' '}
                                requerimiento alimentario especial
                            </span>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            {dietarySummary.lactose > 0 && (
                                <span className="px-2.5 py-1 bg-amber-500/15 text-amber-200 rounded-xl border border-amber-400/25 font-semibold text-[11px]">
                                    🥛 Sin lactosa: {dietarySummary.lactose}
                                </span>
                            )}
                            {dietarySummary.celiac > 0 && (
                                <span className="px-2.5 py-1 bg-rose-500/15 text-rose-200 rounded-xl border border-rose-400/25 font-semibold text-[11px]">
                                    🌾 Celíacos: {dietarySummary.celiac}
                                </span>
                            )}
                            {dietarySummary.vegan > 0 && (
                                <span className="px-2.5 py-1 bg-emerald-500/15 text-emerald-200 rounded-xl border border-emerald-400/25 font-semibold text-[11px]">
                                    🥬 Vegano / Veggie: {dietarySummary.vegan}
                                </span>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* 5 KPI METRIC CARDS */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                {cards.map((card, idx) => {
                    const Icon = card.icon;
                    return (
                        <div
                            key={idx}
                            className={`relative overflow-hidden p-5 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 ${card.hoverBorder} transition-all duration-200 hover:shadow-md flex flex-col justify-between gap-4`}
                        >
                            {/* Subtle top color accent line */}
                            <div className={`absolute top-0 left-0 right-0 h-1 bg-gradient-to-r ${card.accentBar} opacity-80`} />

                            <div className="flex items-start justify-between gap-2 pt-0.5">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-stone-500 dark:text-zinc-400 leading-snug">
                                    {card.title}
                                </span>
                                <div className={`w-10 h-10 rounded-xl border flex items-center justify-center shrink-0 ${card.iconBg} ${card.textColor}`}>
                                    <Icon className="w-5 h-5" />
                                </div>
                            </div>

                            <div>
                                <div className="font-serif-luxury text-3xl sm:text-4xl font-semibold text-stone-900 dark:text-white tracking-tight leading-none">
                                    {card.value}
                                </div>
                                <div className="text-xs text-stone-500 dark:text-zinc-400 mt-2 font-medium leading-snug">
                                    {card.subtitle}
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
