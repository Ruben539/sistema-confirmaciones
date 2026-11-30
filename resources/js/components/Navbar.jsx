import React from 'react';
import { Heart, Calendar, MapPin, RefreshCw, LogOut, User, Sun, Moon, Bot } from 'lucide-react';
import { getPlan } from '../plans';

export default function Navbar({ event, user, onRefresh, onLogout, theme, onToggleTheme, onOpenUpgradeBot }) {
    return (
        <header className="bg-[#FFFDFB]/95 dark:bg-[#120D0F]/95 backdrop-blur-xl border-b border-stone-200/80 dark:border-zinc-800/90 sticky top-0 z-30 px-3 sm:px-6 py-2.5 transition-colors shadow-xs w-full overflow-hidden">
            <div className="max-w-7xl mx-auto flex items-center justify-between gap-2">
                {/* Left: Icon, Event Title & Badge */}
                <div className="flex items-center gap-2.5 min-w-0 flex-1">
                    <div className="h-9 w-9 rounded-2xl bg-gradient-to-br from-[#2B1820] via-[#4A2230] to-[#B97D56] p-[1.5px] shadow-sm shrink-0">
                        <div className="h-full w-full bg-[#1C1015] rounded-[14px] flex items-center justify-center">
                            <Heart className="w-4 h-4 text-amber-200 fill-amber-200/20" />
                        </div>
                    </div>

                    <div className="flex items-center gap-2.5 min-w-0">
                        <h1
                            className="font-serif-luxury text-base sm:text-lg font-semibold tracking-tight text-stone-900 dark:text-stone-100 truncate max-w-[150px] sm:max-w-[230px] md:max-w-xs xl:max-w-md"
                            title={event?.couple_names || event?.title}
                        >
                            {event?.couple_names || event?.title || 'Sistema de Eventos'}
                        </h1>
                        {event && (
                            <button
                                type="button"
                                onClick={onOpenUpgradeBot}
                                className="hidden sm:inline-flex items-center gap-1.5 text-[10px] font-semibold tracking-wider uppercase px-2.5 py-1 rounded-full bg-amber-50 dark:bg-amber-200/10 hover:bg-amber-100/80 dark:hover:bg-amber-200/15 text-amber-900 dark:text-amber-200 border border-amber-200/80 dark:border-amber-200/20 transition-all shrink-0 cursor-pointer"
                                title="Cambiar o solicitar ampliación de plan con el Bot de Soporte"
                            >
                                <Bot className="w-3.5 h-3.5 text-rose-600 dark:text-amber-300" />
                                <span>{getPlan(event.plan_type).label} ({event.max_guests} máx)</span>
                            </button>
                        )}
                    </div>
                </div>

                {/* Right: Actions, Event Info, Theme Toggle & User Info */}
                <div className="flex items-center gap-1.5 sm:gap-2 text-xs font-medium text-stone-700 dark:text-zinc-200 shrink-0">
                    {/* Date Pill */}
                    {event?.event_date && (
                        <div className="hidden md:flex items-center gap-1.5 bg-stone-100/80 dark:bg-zinc-900 px-2.5 py-1.5 rounded-xl border border-stone-200/80 dark:border-zinc-800 text-stone-700 dark:text-zinc-200 font-semibold whitespace-nowrap text-[11px]">
                            <Calendar className="w-3.5 h-3.5 text-rose-500 dark:text-amber-300 shrink-0" />
                            <span>{new Date(event.event_date + 'T00:00:00').toLocaleDateString('es-ES', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' })}</span>
                        </div>
                    )}

                    {/* Status Pill (Activo vs Finalizado) */}
                    {event && (() => {
                        const isPast = event.event_date && new Date(event.event_date + 'T23:59:59') < new Date();
                        const isCompleted = event.status === 'completed' || isPast;
                        return (
                            <span className={`hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl text-[10px] font-bold uppercase tracking-wider border ${
                                isCompleted
                                    ? 'bg-stone-100 dark:bg-zinc-900 text-stone-500 dark:text-zinc-400 border-stone-200 dark:border-zinc-800'
                                    : 'bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border-emerald-200/80 dark:border-emerald-800/60'
                            }`}>
                                <span className={`w-1.5 h-1.5 rounded-full ${isCompleted ? 'bg-stone-400' : 'bg-emerald-500'}`} />
                                {isCompleted ? 'Finalizado' : 'Activo'}
                            </span>
                        );
                    })()}

                    {/* Location Pill */}
                    {event?.location && (
                        <div className="hidden xl:flex items-center gap-1.5 bg-stone-100/80 dark:bg-zinc-900 px-2.5 py-1.5 rounded-xl border border-stone-200/80 dark:border-zinc-800 text-stone-700 dark:text-zinc-200 font-semibold whitespace-nowrap text-[11px]">
                            <MapPin className="w-3.5 h-3.5 text-rose-500 dark:text-amber-300 shrink-0" />
                            <span className="max-w-[120px] sm:max-w-[150px] truncate">{event.location}</span>
                        </div>
                    )}

                    {/* Theme Toggle Button */}
                    <button
                        type="button"
                        onClick={onToggleTheme}
                        title={theme === 'dark' ? 'Cambiar a Modo Claro' : 'Cambiar a Modo Oscuro'}
                        className="px-2.5 py-1.5 rounded-xl bg-stone-100/90 dark:bg-zinc-900 hover:bg-stone-200/80 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-100 transition-all border border-stone-200/80 dark:border-zinc-800 flex items-center gap-1.5 font-semibold shrink-0 text-xs cursor-pointer"
                    >
                        {theme === 'dark' ? (
                            <>
                                <Sun className="w-3.5 h-3.5 text-amber-300" />
                                <span className="inline">Claro</span>
                            </>
                        ) : (
                            <>
                                <Moon className="w-3.5 h-3.5 text-indigo-600" />
                                <span className="inline">Oscuro</span>
                            </>
                        )}
                    </button>

                    {/* Refresh Button */}
                    <button
                        type="button"
                        onClick={onRefresh}
                        title="Actualizar datos"
                        className="p-2 rounded-xl bg-stone-100/90 dark:bg-zinc-900 hover:bg-stone-200/80 dark:hover:bg-zinc-800 text-stone-600 dark:text-zinc-200 transition-colors border border-stone-200/80 dark:border-zinc-800 shrink-0 cursor-pointer"
                    >
                        <RefreshCw className="w-3.5 h-3.5" />
                    </button>

                    {/* User Badge & Logout */}
                    {user && (
                        <div className="flex items-center gap-1 sm:gap-1.5 pl-1.5 sm:pl-2 border-l border-stone-200 dark:border-zinc-800 shrink-0">
                            <div className="flex items-center gap-1.5 bg-rose-50/90 dark:bg-amber-200/10 text-rose-950 dark:text-amber-100 px-2.5 py-1.5 rounded-xl border border-rose-200/70 dark:border-amber-200/20 font-semibold whitespace-nowrap text-xs">
                                <User className="w-3.5 h-3.5 text-rose-600 dark:text-amber-300 shrink-0" />
                                <span className="truncate max-w-[80px] sm:max-w-[120px]">{user.name}</span>
                            </div>

                            <button
                                type="button"
                                onClick={onLogout}
                                title="Cerrar sesión"
                                className="p-2 rounded-xl text-stone-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition-colors shrink-0 cursor-pointer"
                            >
                                <LogOut className="w-3.5 h-3.5" />
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </header>
    );
}
