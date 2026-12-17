import React, { useState } from 'react';
import { Heart, LayoutDashboard, Calendar, Users, Settings, Plus, LogOut, ChevronLeft, ChevronRight, Sparkles, ShieldCheck, UserCheck, Radio, Sun, Moon, LayoutGrid, Bot, Clock, Tag, Smartphone, MessageSquare, Phone, FileSpreadsheet, ClipboardList, Wallet, PackageX, Tags, Upload, Contact, Ticket } from 'lucide-react';

// "Casita Quinta" menu: one screen per sheet of the old Excel
const CASITA_ITEMS = [
    { id: 'casita_dashboard', label: 'Resumen', icon: LayoutDashboard },
    { id: 'casita_events', label: 'Registro de eventos', icon: ClipboardList },
    { id: 'casita_clients', label: 'Clientes', icon: Contact },
    { id: 'casita_payments', label: 'Pagos', icon: Wallet },
    { id: 'casita_guarantees', label: 'Garantías', icon: ShieldCheck },
    { id: 'casita_losses', label: 'Pérdidas y bebidas', icon: PackageX },
    { id: 'casita_catalog', label: 'Lista de precios', icon: Tags },
    { id: 'casita_import', label: 'Importar Excel', icon: Upload },
];

export default function Sidebar({
    user,
    events,
    activeEvent,
    onSelectEvent,
    activeTab,
    setActiveTab,
    onOpenCreateEvent,
    onOpenSettings,
    onOpenUpgradeBot,
    onLogout,
    theme,
    onToggleTheme,
    pendingRequestsCount = 0,
    pendingContracts = { event: 0, casita: 0 },
    hasAppUpdate = false,
    unreadMessages = 0
}) {
    const [collapsed, setCollapsed] = useState(false);

    const isAdmin = user?.role === 'admin';
    // Anfitriona: only the guest list (the backend enforces it too)
    const isHostess = user?.role === 'hostess';
    const isPlanner = user?.role === 'planner';

    const navItemClass = (isActive) =>
        `w-full flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-xs font-semibold transition-all cursor-pointer ${
            isActive
                ? 'bg-gradient-to-r from-[#2B1820] via-[#3E202C] to-[#522737] text-amber-100 border border-amber-200/20 shadow-md shadow-black/15'
                : 'text-stone-600 dark:text-zinc-400 hover:bg-stone-100/90 dark:hover:bg-white/[0.05] hover:text-stone-900 dark:hover:text-white border border-transparent'
        }`;

    return (
        <aside className={`bg-[#FFFDFB] dark:bg-[#120D0F] border-r border-stone-200/80 dark:border-zinc-800/90 transition-all duration-300 flex flex-col justify-between sticky top-0 h-screen z-40 ${collapsed ? 'w-20' : 'w-64'}`}>
            {/* Top Logo & Collapse Toggle */}
            <div className="overflow-y-auto no-scrollbar">
                <div className="p-4 border-b border-stone-200/70 dark:border-zinc-800/80 flex items-center justify-between">
                    {!collapsed && (
                        <div className="flex items-center gap-2.5">
                            <div className="h-10 w-10 rounded-2xl bg-gradient-to-br from-[#2B1820] via-[#4A2230] to-[#B97D56] p-[1.5px] shadow-md shrink-0">
                                <div className="h-full w-full bg-[#1C1015] rounded-[14px] flex items-center justify-center">
                                    <Heart className="w-4 h-4 text-amber-200 fill-amber-200/20" />
                                </div>
                            </div>
                            <div className="min-w-0">
                                <h1 className="font-serif-luxury text-base font-semibold tracking-tight text-stone-900 dark:text-stone-100 leading-tight">
                                    Wedding Planner
                                </h1>
                                <span className="text-[9px] font-bold uppercase tracking-[0.22em] text-rose-600 dark:text-amber-300/80">
                                    Pro System
                                </span>
                            </div>
                        </div>
                    )}

                    <button
                        type="button"
                        onClick={() => setCollapsed(!collapsed)}
                        className="p-2 rounded-xl text-stone-400 hover:text-stone-800 dark:hover:text-white hover:bg-stone-100 dark:hover:bg-zinc-800 transition-colors mx-auto cursor-pointer"
                        title={collapsed ? 'Expandir menú' : 'Colapsar menú'}
                    >
                        {collapsed ? <ChevronRight className="w-4 h-4" /> : <ChevronLeft className="w-4 h-4" />}
                    </button>
                </div>

                {/* Event Selector Header */}
                {events && events.length > 0 && !collapsed && (
                    <div className="p-3.5 border-b border-stone-200/70 dark:border-zinc-800/80 bg-stone-50/70 dark:bg-white/[0.02]">
                        <div className="flex items-center justify-between mb-1.5">
                            <label className="text-[10px] font-bold text-stone-500 dark:text-zinc-400 uppercase tracking-[0.16em] flex items-center gap-1.5">
                                <Calendar className="w-3 h-3 text-rose-500 dark:text-amber-300" /> Evento Activo
                            </label>
                            <span className="text-[10px] font-semibold text-rose-700 dark:text-amber-200 bg-rose-100/70 dark:bg-amber-200/10 border border-rose-200/60 dark:border-amber-200/15 px-2 py-0.5 rounded-full">
                                {events.length} {events.length === 1 ? 'evento' : 'eventos'}
                            </span>
                        </div>

                        <select
                            value={activeEvent?.id || ''}
                            onChange={(e) => {
                                const ev = events.find(item => item.id === parseInt(e.target.value, 10));
                                if (ev) onSelectEvent(ev);
                            }}
                            className="w-full text-xs font-semibold rounded-xl border border-stone-200 dark:border-zinc-700/80 bg-white dark:bg-zinc-900 text-stone-900 dark:text-white pl-3 pr-8 py-2.5 shadow-xs outline-none focus:ring-2 focus:ring-rose-500/25 focus:border-rose-400 truncate cursor-pointer transition-all"
                        >
                            {events.map(ev => {
                                const plannerCleanName = ev.planner?.name ? ev.planner.name.replace(/\s*\([^)]*\)/g, '').trim() : '';
                                const titleText = ev.couple_names || ev.title;
                                const isPast = ev.event_date && new Date(ev.event_date + 'T23:59:59') < new Date();
                                const isCompleted = ev.status === 'completed' || isPast;
                                const statusSuffix = isCompleted ? ' (Finalizado)' : '';
                                const optionLabel = (plannerCleanName ? `${titleText} (${plannerCleanName})` : titleText) + statusSuffix;
                                return (
                                    <option key={ev.id} value={ev.id} title={optionLabel}>
                                        {optionLabel}
                                    </option>
                                );
                            })}
                        </select>
                    </div>
                )}

                {/* Main Navigation Items */}
                <nav className="p-3 space-y-1">
                    {!isHostess && (
                        <button
                            type="button"
                            onClick={() => setActiveTab('dashboard')}
                            className={navItemClass(activeTab === 'dashboard')}
                        >
                            <LayoutDashboard className={`w-4 h-4 shrink-0 ${activeTab === 'dashboard' ? 'text-amber-200' : ''}`} />
                            {!collapsed && <span>Panel de Confirmaciones</span>}
                        </button>
                    )}

                    <button
                        type="button"
                        onClick={() => setActiveTab('guests')}
                        className={navItemClass(activeTab === 'guests')}
                    >
                        <Users className={`w-4 h-4 shrink-0 ${activeTab === 'guests' ? 'text-amber-200' : ''}`} />
                        {!collapsed && <span>Lista de Invitados</span>}
                    </button>

                    <button
                        type="button"
                        onClick={() => setActiveTab('bracelets')}
                        className={navItemClass(activeTab === 'bracelets')}
                    >
                        <Ticket className={`w-4 h-4 shrink-0 ${activeTab === 'bracelets' ? 'text-amber-200' : ''}`} />
                        {!collapsed && <span>Pulseras y Acceso</span>}
                    </button>

                    {!isHostess && (
                        <>
                            <button
                                type="button"
                                onClick={() => setActiveTab('messages')}
                                className={`${navItemClass(activeTab === 'messages')} justify-between`}
                            >
                                <span className="flex items-center gap-3">
                                    <MessageSquare className={`w-4 h-4 shrink-0 ${activeTab === 'messages' ? 'text-amber-200' : ''}`} />
                                    {!collapsed && <span>Mensajes</span>}
                                </span>
                                {unreadMessages > 0 && (
                                    collapsed
                                        ? <span className="w-2 h-2 rounded-full bg-emerald-500" />
                                        : <span className="min-w-[18px] h-[18px] px-1.5 rounded-full text-[10px] font-bold bg-emerald-500 text-white flex items-center justify-center">{unreadMessages > 99 ? '99+' : unreadMessages}</span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('ai-list')}
                                className={navItemClass(activeTab === 'ai-list')}
                            >
                                <FileSpreadsheet className={`w-4 h-4 shrink-0 ${activeTab === 'ai-list' ? 'text-amber-200' : 'text-emerald-600 dark:text-emerald-400'}`} />
                                {!collapsed && <span>Planilla de invitados</span>}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('whatsapp')}
                                className={navItemClass(activeTab === 'whatsapp')}
                            >
                                <Phone className={`w-4 h-4 shrink-0 ${activeTab === 'whatsapp' ? 'text-amber-200' : ''}`} />
                                {!collapsed && <span>WhatsApp</span>}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('tables')}
                                className={navItemClass(activeTab === 'tables')}
                            >
                                <LayoutGrid className={`w-4 h-4 shrink-0 ${activeTab === 'tables' ? 'text-amber-200' : ''}`} />
                                {!collapsed && <span>Distribución de Mesas</span>}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('timing')}
                                className={navItemClass(activeTab === 'timing')}
                            >
                                <Clock className={`w-4 h-4 shrink-0 ${activeTab === 'timing' ? 'text-amber-200' : ''}`} />
                                {!collapsed && <span>Timing del Evento</span>}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('invitation')}
                                className={navItemClass(activeTab === 'invitation')}
                            >
                                <Sparkles className={`w-4 h-4 shrink-0 ${activeTab === 'invitation' ? 'text-amber-200' : 'text-amber-500'}`} />
                                {!collapsed && <span>Invitación & Fiesta</span>}
                            </button>

                            {(isAdmin || isPlanner) && (
                                <button
                                    type="button"
                                    onClick={() => setActiveTab('hostesses')}
                                    className={navItemClass(activeTab === 'hostesses')}
                                >
                                    <UserCheck className={`w-4 h-4 shrink-0 ${activeTab === 'hostesses' ? 'text-amber-200' : ''}`} />
                                    {!collapsed && <span>Anfitrionas</span>}
                                </button>
                            )}
                        </>
                    )}

                    {/* Mobile app download */}
                    <button
                        type="button"
                        onClick={() => setActiveTab('app')}
                        className={`${navItemClass(activeTab === 'app')} justify-between`}
                    >
                        <span className="flex items-center gap-3">
                            <Smartphone className={`w-4 h-4 shrink-0 ${activeTab === 'app' ? 'text-amber-200' : ''}`} />
                            {!collapsed && <span>Aplicación</span>}
                        </span>
                        {hasAppUpdate && (
                            collapsed
                                ? <span className="w-2 h-2 rounded-full bg-rose-500 animate-pulse" />
                                : <span className="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white animate-pulse">Nuevo</span>
                        )}
                    </button>

                    {/* Casita Quinta: venue administration */}
                    {isAdmin && (
                        <div className="pt-3 mt-2 border-t border-stone-200/60 dark:border-zinc-800/70 space-y-1">
                            {!collapsed && (
                                <div className="px-3 text-[10px] font-bold text-amber-600 dark:text-amber-300/80 uppercase tracking-[0.18em] mb-1.5">
                                    Casita Quinta
                                </div>
                            )}
                            {CASITA_ITEMS.map(({ id, label, icon: Icon }) => (
                                <button
                                    key={id}
                                    type="button"
                                    onClick={() => setActiveTab(id)}
                                    title={label}
                                    className={`${navItemClass(activeTab === id)} justify-between`}
                                >
                                    <span className="flex items-center gap-3">
                                        <Icon className={`w-4 h-4 shrink-0 ${activeTab === id ? 'text-amber-200' : 'text-amber-600/80 dark:text-amber-400/80'}`} />
                                        {!collapsed && <span>{label}</span>}
                                    </span>
                                    {!collapsed && id === 'casita_events' && pendingContracts.casita > 0 && (
                                        <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white shadow-sm" title="Eventos sin contrato firmado">
                                            {pendingContracts.casita}
                                        </span>
                                    )}
                                </button>
                            ))}
                        </div>
                    )}

                    {/* Admin Navigation Options */}
                    {isAdmin && (
                        <div className="pt-3 mt-2 border-t border-stone-200/60 dark:border-zinc-800/70 space-y-1">
                            {!collapsed && (
                                <div className="px-3 text-[10px] font-bold text-amber-600 dark:text-amber-300/80 uppercase tracking-[0.18em] mb-1.5">
                                    Administración
                                </div>
                            )}
                            <button
                                type="button"
                                onClick={() => setActiveTab('planners')}
                                className={`${navItemClass(activeTab === 'planners')} justify-between`}
                            >
                                <div className="flex items-center gap-3">
                                    <UserCheck className={`w-4 h-4 shrink-0 ${activeTab === 'planners' ? 'text-amber-200' : 'text-amber-600/80 dark:text-amber-400/80'}`} />
                                    {!collapsed && <span>Planners & Planes</span>}
                                </div>
                                {!collapsed && pendingRequestsCount > 0 && (
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white animate-pulse shadow-sm">
                                        {pendingRequestsCount}
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('events_admin')}
                                className={`${navItemClass(activeTab === 'events_admin')} justify-between`}
                            >
                                <span className="flex items-center gap-3">
                                    <Calendar className={`w-4 h-4 shrink-0 ${activeTab === 'events_admin' ? 'text-amber-200' : 'text-amber-600/80 dark:text-amber-400/80'}`} />
                                    {!collapsed && <span>Eventos & Asignaciones</span>}
                                </span>
                                {!collapsed && pendingContracts.event > 0 && (
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white shadow-sm" title="Eventos sin contrato firmado">
                                        {pendingContracts.event}
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('event_types')}
                                className={navItemClass(activeTab === 'event_types')}
                            >
                                <Tag className={`w-4 h-4 shrink-0 ${activeTab === 'event_types' ? 'text-amber-200' : 'text-amber-600/80 dark:text-amber-400/80'}`} />
                                {!collapsed && <span>Tipos de Eventos</span>}
                            </button>
                        </div>
                    )}

                    {/* Assigned Events Sub-List */}
                    {!collapsed && events.length > 0 && (
                        <div className="pt-3 mt-2 border-t border-stone-200/60 dark:border-zinc-800/70">
                            <div className="px-3 text-[10px] font-bold text-stone-400 dark:text-zinc-500 uppercase tracking-[0.16em] mb-1.5">
                                Mis Eventos Asignados
                            </div>
                            <div className="space-y-1 max-h-36 overflow-y-auto pr-1">
                                {events.map(ev => {
                                    const isCurrent = activeEvent?.id === ev.id;
                                    const isPast = ev.event_date && new Date(ev.event_date + 'T23:59:59') < new Date();
                                    const isCompleted = ev.status === 'completed' || isPast;

                                    return (
                                        <button
                                            key={ev.id}
                                            type="button"
                                            onClick={() => { onSelectEvent(ev); setActiveTab('dashboard'); }}
                                            className={`w-full flex items-center justify-between text-left p-2.5 rounded-xl text-xs font-medium transition-all cursor-pointer ${
                                                isCurrent
                                                    ? 'bg-rose-500/10 dark:bg-amber-200/10 text-rose-800 dark:text-amber-200 border border-rose-300/60 dark:border-amber-200/20 font-semibold'
                                                    : 'text-stone-600 dark:text-zinc-400 hover:bg-stone-100 dark:hover:bg-white/[0.04]'
                                            }`}
                                        >
                                            <div className="truncate pr-1">
                                                <div className="truncate">{ev.couple_names || ev.title}</div>
                                                <div className="flex items-center gap-1.5 mt-0.5">
                                                    {ev.event_date && (
                                                        <span className="text-[10px] text-stone-400 font-normal">{ev.event_date}</span>
                                                    )}
                                                    <span className={`text-[9px] px-1.5 py-0.2 rounded font-semibold ${
                                                        isCompleted
                                                            ? 'bg-stone-200/80 dark:bg-zinc-800 text-stone-600 dark:text-zinc-400'
                                                            : 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300'
                                                    }`}>
                                                        {isCompleted ? 'Finalizado' : 'Activo'}
                                                    </span>
                                                </div>
                                            </div>
                                            {isCurrent && <Radio className="w-3.5 h-3.5 text-rose-500 dark:text-amber-300 shrink-0" />}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    <div className="pt-2 space-y-1">
                        {activeEvent && !isHostess && (
                            <button
                                type="button"
                                onClick={onOpenUpgradeBot}
                                className="w-full flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-xs font-semibold text-amber-800 dark:text-amber-300 bg-amber-50/70 dark:bg-amber-950/30 hover:bg-amber-100/70 dark:hover:bg-amber-950/50 transition-all border border-amber-200/70 dark:border-amber-800/40 cursor-pointer"
                                title="Solicitar ampliación o cambio de plan al bot"
                            >
                                <Bot className="w-4 h-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                {!collapsed && <span>Solicitar Cambio de Plan</span>}
                            </button>
                        )}

                        {isAdmin && activeEvent && (
                            <button
                                type="button"
                                onClick={onOpenSettings}
                                className={navItemClass(false)}
                                title="Configurar detalles del evento"
                            >
                                <Settings className="w-4 h-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                {!collapsed && <span>Configurar Evento</span>}
                            </button>
                        )}

                        <button
                            type="button"
                            onClick={onToggleTheme}
                            className={navItemClass(false)}
                            title={theme === 'dark' ? 'Cambiar a Modo Claro' : 'Cambiar a Modo Oscuro'}
                        >
                            {theme === 'dark' ? (
                                <Sun className="w-4 h-4 shrink-0 text-amber-400" />
                            ) : (
                                <Moon className="w-4 h-4 shrink-0 text-indigo-600" />
                            )}
                            {!collapsed && <span>Modo {theme === 'dark' ? 'Claro' : 'Oscuro'}</span>}
                        </button>
                    </div>

                    {/* Admin Action: Create Event */}
                    {isAdmin && (
                        <div className="pt-2">
                            <button
                                type="button"
                                onClick={onOpenCreateEvent}
                                className="w-full flex items-center justify-center gap-2 px-3.5 py-2.5 rounded-xl bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 text-[#1B1015] text-xs font-bold tracking-wide transition-all shadow-md active:scale-[0.98] cursor-pointer"
                            >
                                <Plus className="w-4 h-4" />
                                {!collapsed && <span>Crear Evento</span>}
                            </button>
                        </div>
                    )}
                </nav>
            </div>

            {/* Bottom User Info & Logout */}
            <div className="p-3 border-t border-stone-200/70 dark:border-zinc-800/80 bg-stone-50/70 dark:bg-black/20">
                {!collapsed ? (
                    <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2.5 overflow-hidden">
                            <div className={`w-9 h-9 rounded-xl text-amber-100 flex items-center justify-center shrink-0 ${isAdmin ? 'bg-gradient-to-br from-[#2B1820] to-amber-700' : 'bg-gradient-to-br from-[#2B1820] to-rose-700'}`}>
                                {isAdmin ? <ShieldCheck className="w-4 h-4" /> : <UserCheck className="w-4 h-4" />}
                            </div>
                            <div className="truncate">
                                <div className="text-xs font-bold text-stone-900 dark:text-white truncate">{user?.name}</div>
                                <div className="text-[10px] font-semibold text-stone-500 dark:text-zinc-400 uppercase tracking-wider">
                                    {isAdmin ? 'Administrador' : isHostess ? 'Anfitriona' : 'Wedding Planner'}
                                </div>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={onLogout}
                            title="Cerrar Sesión"
                            className="p-2 rounded-xl text-stone-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                        >
                            <LogOut className="w-4 h-4" />
                        </button>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={onLogout}
                        title="Cerrar Sesión"
                        className="w-full p-2.5 rounded-xl text-stone-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-zinc-800 transition-colors flex items-center justify-center cursor-pointer"
                    >
                        <LogOut className="w-5 h-5" />
                    </button>
                )}
            </div>
        </aside>
    );
}
