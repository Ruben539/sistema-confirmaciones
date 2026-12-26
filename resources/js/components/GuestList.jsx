import React, { useState, useMemo } from 'react';
import * as XLSX from 'xlsx';
import { canRemind, usesExternalInvitation } from '../externalInvitation';
import {
    Search, Plus, Upload, Send, Trash2, Copy, Check, Pencil, CheckCircle2,
    Clock, Utensils, ChevronLeft, ChevronRight, ArrowUpDown, Filter, Users,
    User, Download, QrCode, BellRing, AlertCircle, X, MapPin
} from 'lucide-react';

const STATUS_SELECT_STYLES = {
    attended: 'bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border-emerald-200/80 dark:border-emerald-800/60',
    confirmed: 'bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border-emerald-200/80 dark:border-emerald-800/60',
    pending: 'bg-amber-50 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300 border-amber-200/80 dark:border-amber-800/60',
    declined: 'bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300 border-rose-200/80 dark:border-rose-800/60',
};

export default function GuestList({
    guests,
    onOpenAddModal,
    onOpenExcelModal,
    onOpenWhatsAppModal,
    onEditGuest,
    onUpdateGuest,
    onDeleteGuest,
    onClearAll,
    onMarkSent,
    onResendQr,
    onSendReminder,
    onRemindAllPending,
    onSendCorrections,
    onSendCountCorrection,
    onCorrectLocation,
    event = null,
    onMergeGuests,
    // Anfitriona: only sees the list (no adding, importing, sending, editing or deleting)
    readOnly = false,
    eventTitle = ''
}) {
    const [searchTerm, setSearchTerm] = useState('');
    const [statusFilter, setStatusFilter] = useState('all'); // 'all', 'confirmed', 'pending', 'declined'
    const [tableFilter, setTableFilter] = useState('all'); // 'all', 'assigned', 'unassigned'
    const [categoryFilter, setCategoryFilter] = useState('all'); // 'all', 'adults', 'youth', 'children'
    const [copiedToken, setCopiedToken] = useState(null);

    // Sorting State
    const [sortField, setSortField] = useState('name'); // 'name', 'table_number', 'status', 'category'
    const [sortDirection, setSortDirection] = useState('asc');

    // Pagination State
    const [currentPage, setCurrentPage] = useState(1);
    const [pageSize, setPageSize] = useState(25); // 10, 25, 50, 100, 350

    // Selection State
    const [selectedGuestIds, setSelectedGuestIds] = useState([]);

    // Filter logic
    const filteredGuests = useMemo(() => {
        const term = searchTerm.toLowerCase();
        return guests.filter(guest => {
            const matchesSearch =
                guest.name.toLowerCase().includes(term) ||
                guest.phone.includes(searchTerm) ||
                (guest.document_number && guest.document_number.toLowerCase().includes(term)) ||
                (guest.table_number && guest.table_number.toLowerCase().includes(term)) ||
                (guest.notes && guest.notes.toLowerCase().includes(term)) ||
                (guest.companions && guest.companions.toLowerCase().includes(term)) ||
                (Array.isArray(guest.members) && guest.members.some(m =>
                    (m.name && m.name.toLowerCase().includes(term)) ||
                    (m.document_number && m.document_number.toLowerCase().includes(term))
                ));

            if (!matchesSearch) return false;

            if (statusFilter !== 'all' && guest.status !== statusFilter) return false;

            if (tableFilter === 'assigned' && !guest.table_number) return false;
            if (tableFilter === 'unassigned' && guest.table_number) return false;

            if (categoryFilter === 'adults' && (guest.adults || 0) === 0) return false;
            if (categoryFilter === 'youth' && (guest.youth || 0) === 0) return false;
            if (categoryFilter === 'children' && (guest.children || 0) === 0) return false;

            return true;
        });
    }, [guests, searchTerm, statusFilter, tableFilter, categoryFilter]);

    // Sorting logic
    const sortedGuests = useMemo(() => {
        return [...filteredGuests].sort((a, b) => {
            let aVal = a[sortField] || '';
            let bVal = b[sortField] || '';

            if (sortField === 'name') {
                aVal = a.name.toLowerCase();
                bVal = b.name.toLowerCase();
            } else if (sortField === 'companions') {
                const getCompStr = (g) => {
                    if (g.members && g.members.length > 0) {
                        return g.members.map(m => m.name).filter(Boolean).join(' ');
                    }
                    return g.companions || '';
                };
                aVal = getCompStr(a).toLowerCase();
                bVal = getCompStr(b).toLowerCase();
            } else if (sortField === 'table_number') {
                aVal = a.table_number ? a.table_number.toLowerCase() : 'zzzz';
                bVal = b.table_number ? b.table_number.toLowerCase() : 'zzzz';
            } else if (sortField === 'passes') {
                aVal = Number(a.passes) || 1;
                bVal = Number(b.passes) || 1;
            } else if (sortField === 'category') {
                aVal = (a.children || 0) > 0 ? 3 : (a.youth || 0) > 0 ? 2 : 1;
                bVal = (b.children || 0) > 0 ? 3 : (b.youth || 0) > 0 ? 2 : 1;
            }

            if (aVal < bVal) return sortDirection === 'asc' ? -1 : 1;
            if (aVal > bVal) return sortDirection === 'asc' ? 1 : -1;
            return 0;
        });
    }, [filteredGuests, sortField, sortDirection]);

    // Pagination logic
    const totalPages = Math.ceil(sortedGuests.length / pageSize) || 1;
    const paginatedGuests = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return sortedGuests.slice(start, start + pageSize);
    }, [sortedGuests, currentPage, pageSize]);

    // Summary counts for filtered list
    const summaryStats = useMemo(() => {
        return filteredGuests.reduce((acc, g) => {
            // Count people, not invitations: one invitation can include companions
            acc.adults += g.adults || 0;
            acc.youth += g.youth || 0;
            acc.children += g.children || 0;
            acc.people += Math.max(1, (g.adults || 0) + (g.youth || 0) + (g.children || 0));
            acc.total += 1;
            return acc;
        }, { adults: 0, youth: 0, children: 0, people: 0, total: 0 });
    }, [filteredGuests]);

    const handleSort = (field) => {
        if (sortField === field) {
            setSortDirection(prev => prev === 'asc' ? 'desc' : 'asc');
        } else {
            setSortField(field);
            setSortDirection('asc');
        }
    };

    // Excel of the list as shown (current search, filters and order), with the confirmation status
    const handleDownloadExcel = () => {
        const statusLabel = (g) =>
            g.status === 'attended' ? 'Confirmado'
                : g.status === 'confirmed' ? 'Confirmado'
                : g.status === 'declined' ? 'No asiste'
                : 'Pendiente';
        const composition = (g) => {
            const a = g.adults || 0, y = g.youth || 0, c = g.children || 0;
            if (a + y + c <= 1) return y ? 'Joven' : c ? 'Niño' : 'Adulto';
            return [a && `${a} adulto${a > 1 ? 's' : ''}`, y && `${y} joven${y > 1 ? 'es' : ''}`, c && `${c} niño${c > 1 ? 's' : ''}`].filter(Boolean).join(', ');
        };
        const formatTime = (iso) => {
            if (!iso) return '';
            const d = new Date(iso);
            return isNaN(d.getTime()) ? String(iso) : d.toLocaleString('es-ES', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
        };

        const formatCompanions = (g) => {
            if (Array.isArray(g.members) && g.members.length > 0) {
                return g.members
                    .filter(m => m.name)
                    .map(m => m.document_number ? `${m.name} (CI: ${m.document_number})` : m.name)
                    .join(', ');
            }
            return g.companions || '';
        };

        const rows = sortedGuests.map((g, i) => ({
            'Nro': i + 1,
            'Nombre': g.name,
            'Cédula (CI)': g.document_number || '',
            'Teléfono': g.phone || '',
            'Tipo': composition(g),
            'Personas invitadas': Math.max(1, (g.adults || 0) + (g.youth || 0) + (g.children || 0)),
            'Estado de confirmación': statusLabel(g),
            'Personas confirmadas': ['confirmed', 'attended'].includes(g.status) ? (g.confirmed_passes || g.passes || 1) : 0,
            'Mesa': g.table_number || '',
            'Restricción alimentaria': g.dietary_restrictions || '',
            'Acompañantes': formatCompanions(g),
            'Notas': g.notes || '',
            'Invitación por WhatsApp': g.whatsapp_status === 'sent' ? 'Enviada' : 'No enviada',
            'Ingresó al evento': g.status === 'attended' ? (formatTime(g.attended_at) || 'Sí') : '',
            // Groups can come in parts
            'Personas ingresadas': g.status === 'attended' ? (g.attended_people || g.confirmed_passes || g.passes || 1) : 0,
        }));

        const sheet = XLSX.utils.json_to_sheet(rows);
        sheet['!cols'] = [6, 30, 16, 16, 20, 10, 20, 12, 14, 22, 32, 26, 14, 16, 12].map((wch) => ({ wch }));
        sheet['!autofilter'] = { ref: sheet['!ref'] };
        const book = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(book, sheet, 'Invitados');
        const safeTitle = String(eventTitle || 'Evento').replace(/[^\w\sáéíóúñÁÉÍÓÚÑ-]/g, '').trim() || 'Evento';
        const date = new Date().toISOString().slice(0, 10);
        XLSX.writeFile(book, `Invitados_${safeTitle}_${date}.xlsx`);
    };

    const handleCopyLink = (token) => {
        const url = `${window.location.origin}/confirmar/${token}`;
        navigator.clipboard.writeText(url);
        setCopiedToken(token);
        setTimeout(() => setCopiedToken(null), 2000);
    };

    const toggleSelectAllPage = () => {
        const pageIds = paginatedGuests.map(g => g.id);
        const allSelected = pageIds.every(id => selectedGuestIds.includes(id));
        if (allSelected) {
            setSelectedGuestIds(prev => prev.filter(id => !pageIds.includes(id)));
        } else {
            setSelectedGuestIds(prev => Array.from(new Set([...prev, ...pageIds])));
        }
    };

    const toggleSelectGuest = (id) => {
        setSelectedGuestIds(prev =>
            prev.includes(id) ? prev.filter(i => i !== id) : [...prev, id]
        );
    };

    const handleBulkDelete = () => {
        if (window.confirm(`¿Estás seguro de eliminar ${selectedGuestIds.length} invitados seleccionados?`)) {
            selectedGuestIds.forEach(id => onDeleteGuest(id));
            setSelectedGuestIds([]);
        }
    };

    const pendingCorrectionsCount = guests.filter((g) => g.pending_correction_from != null && g.status !== 'declined').length;
    const pendingRemindersCount = guests.filter((g) => canRemind(event, g)).length;
    const confirmedCount = guests.filter(g => g.status === 'confirmed').length;
    const pendingCount = guests.filter(g => g.status === 'pending').length;
    const declinedCount = guests.filter(g => g.status === 'declined').length;

    const sortHeaderClass = (field) =>
        `p-3.5 cursor-pointer select-none transition-colors ${
            sortField === field
                ? 'text-rose-700 dark:text-amber-300'
                : 'hover:text-stone-900 dark:hover:text-white'
        }`;

    return (
        <div className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 rounded-3xl p-5 sm:p-6 shadow-sm space-y-5 font-sans">
            {/* Section Title & Top Action Bar */}
            <div className="flex flex-col xl:flex-row items-stretch xl:items-center justify-between gap-4">
                {/* Search Bar */}
                <div className="relative flex-1 max-w-md">
                    <Search className="w-4 h-4 absolute left-3.5 top-1/2 -translate-y-1/2 text-stone-400" />
                    <input
                        type="text"
                        value={searchTerm}
                        onChange={(e) => {
                            setSearchTerm(e.target.value);
                            setCurrentPage(1);
                        }}
                        placeholder="Buscar por nombre, cédula, teléfono, mesa o notas..."
                        className="w-full text-xs rounded-2xl border border-stone-200/90 dark:border-zinc-700/80 bg-stone-50/80 dark:bg-zinc-900/70 text-stone-900 dark:text-white placeholder:text-stone-400 pl-10 pr-9 py-2.5 font-medium outline-none focus:ring-2 focus:ring-rose-500/25 focus:border-rose-400 dark:focus:border-rose-500/60 transition-all"
                    />
                    {searchTerm && (
                        <button
                            type="button"
                            onClick={() => { setSearchTerm(''); setCurrentPage(1); }}
                            className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-lg text-stone-400 hover:text-stone-700 dark:hover:text-zinc-200 cursor-pointer"
                            title="Limpiar búsqueda"
                        >
                            <X className="w-3.5 h-3.5" />
                        </button>
                    )}
                </div>

                {/* Actions */}
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={handleDownloadExcel}
                        disabled={sortedGuests.length === 0}
                        title="Descarga la lista tal como se ve (con la búsqueda y los filtros aplicados), incluyendo el estado de confirmación"
                        className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white dark:bg-zinc-900 hover:bg-stone-50 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-200 text-xs font-semibold transition-all border border-stone-200/90 dark:border-zinc-700/80 disabled:opacity-45 cursor-pointer"
                    >
                        <Download className="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400" />
                        <span>Excel{sortedGuests.length !== guests.length ? ` (${sortedGuests.length})` : ''}</span>
                    </button>

                    {!readOnly && (
                        <>
                            <button
                                type="button"
                                onClick={onOpenAddModal}
                                className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-stone-100/90 dark:bg-zinc-800/90 hover:bg-stone-200/80 dark:hover:bg-zinc-700 text-stone-800 dark:text-zinc-100 text-xs font-semibold transition-all border border-stone-200/80 dark:border-zinc-700 cursor-pointer"
                            >
                                <Plus className="w-3.5 h-3.5 text-indigo-500" />
                                <span>Agregar Uno</span>
                            </button>

                            <button
                                type="button"
                                onClick={onOpenExcelModal}
                                className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-100 dark:hover:bg-emerald-900/50 text-xs font-semibold transition-all border border-emerald-200/80 dark:border-emerald-800/60 cursor-pointer"
                            >
                                <Upload className="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400" />
                                <span>Subir Excel</span>
                            </button>

                            {onSendCorrections && pendingCorrectionsCount > 0 && (
                                <button
                                    type="button"
                                    onClick={onSendCorrections}
                                    title="Invitados a los que les cambió la cantidad después de recibir la invitación o confirmar"
                                    className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-rose-50 dark:bg-rose-950/40 text-rose-700 dark:text-rose-300 hover:bg-rose-100 dark:hover:bg-rose-900/50 text-xs font-semibold transition-all border border-rose-200/80 dark:border-rose-800/60 cursor-pointer"
                                >
                                    <Send className="w-3.5 h-3.5" />
                                    <span>Correcciones ({pendingCorrectionsCount})</span>
                                </button>
                            )}

                            {onCorrectLocation && (
                                <button
                                    type="button"
                                    onClick={onCorrectLocation}
                                    title="Cambiar la ubicación del evento y avisar a los confirmados y a los pendientes"
                                    className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white dark:bg-zinc-900 hover:bg-stone-50 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-200 text-xs font-semibold transition-all border border-stone-200/90 dark:border-zinc-700/80 cursor-pointer"
                                >
                                    <MapPin className="w-3.5 h-3.5 text-rose-500" />
                                    <span>Corregir ubicación</span>
                                </button>
                            )}

                            {onRemindAllPending && pendingRemindersCount > 0 && (
                                <button
                                    type="button"
                                    onClick={onRemindAllPending}
                                    title={usesExternalInvitation(event) ? 'Recordatorio a quienes no respondieron o les falta mandar un dato' : 'Recordatorio a quienes recibieron la invitación y no respondieron'}
                                    className="flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-amber-50 dark:bg-amber-950/40 text-amber-700 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-900/50 text-xs font-semibold transition-all border border-amber-200/80 dark:border-amber-800/60 cursor-pointer"
                                >
                                    <BellRing className="w-3.5 h-3.5" />
                                    <span>Recordar ({pendingRemindersCount})</span>
                                </button>
                            )}

                            {onOpenWhatsAppModal && (
                                <button
                                    type="button"
                                    onClick={onOpenWhatsAppModal}
                                    className="flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-gradient-to-r from-emerald-600 to-green-600 hover:from-emerald-700 hover:to-green-700 text-white text-xs font-bold transition-all shadow-md shadow-emerald-600/20 active:scale-[0.98] cursor-pointer"
                                >
                                    <Send className="w-3.5 h-3.5" />
                                    <span>Enviar WhatsApp</span>
                                </button>
                            )}

                            {guests.length > 0 && (
                                <button
                                    type="button"
                                    onClick={onClearAll}
                                    title="Borrar toda la lista"
                                    className="p-2.5 rounded-xl text-stone-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40 border border-transparent hover:border-rose-200/60 dark:hover:border-rose-900/50 transition-colors cursor-pointer"
                                >
                                    <Trash2 className="w-4 h-4" />
                                </button>
                            )}
                        </>
                    )}
                </div>
            </div>

            {/* Filter Tabs & Options */}
            <div className="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-3.5 pb-4 border-b border-stone-100 dark:border-zinc-800/80">
                <div className="inline-flex items-center gap-1 p-1 rounded-2xl bg-stone-100/80 dark:bg-zinc-900/80 border border-stone-200/70 dark:border-zinc-800 overflow-x-auto max-w-full">
                    <button
                        type="button"
                        onClick={() => { setStatusFilter('all'); setCurrentPage(1); }}
                        className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all whitespace-nowrap cursor-pointer ${
                            statusFilter === 'all'
                                ? 'bg-[#2B1820] text-amber-100 dark:bg-amber-200 dark:text-[#1B1015] shadow-sm'
                                : 'text-stone-600 dark:text-zinc-400 hover:text-stone-900 dark:hover:text-white'
                        }`}
                    >
                        Todos <span className="opacity-75 ml-0.5">({guests.length})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => { setStatusFilter('confirmed'); setCurrentPage(1); }}
                        className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all whitespace-nowrap cursor-pointer ${
                            statusFilter === 'confirmed'
                                ? 'bg-emerald-600 text-white shadow-sm'
                                : 'text-stone-600 dark:text-zinc-400 hover:text-emerald-700 dark:hover:text-emerald-300'
                        }`}
                    >
                        Confirmados <span className="opacity-80 ml-0.5">({confirmedCount})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => { setStatusFilter('pending'); setCurrentPage(1); }}
                        className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all whitespace-nowrap cursor-pointer ${
                            statusFilter === 'pending'
                                ? 'bg-amber-500 text-white shadow-sm'
                                : 'text-stone-600 dark:text-zinc-400 hover:text-amber-700 dark:hover:text-amber-300'
                        }`}
                    >
                        Pendientes <span className="opacity-80 ml-0.5">({pendingCount})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => { setStatusFilter('declined'); setCurrentPage(1); }}
                        className={`px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all whitespace-nowrap cursor-pointer ${
                            statusFilter === 'declined'
                                ? 'bg-rose-600 text-white shadow-sm'
                                : 'text-stone-600 dark:text-zinc-400 hover:text-rose-700 dark:hover:text-rose-300'
                        }`}
                    >
                        Rechazados <span className="opacity-80 ml-0.5">({declinedCount})</span>
                    </button>
                </div>

                {/* Secondary Filters & Page Size */}
                <div className="flex flex-wrap items-center gap-2 shrink-0 self-end lg:self-auto">
                    {/* Filter by Category */}
                    <div className="flex items-center gap-1.5 text-xs text-stone-500">
                        <Filter className="w-3.5 h-3.5 text-stone-400" />
                        <select
                            value={categoryFilter}
                            onChange={(e) => { setCategoryFilter(e.target.value); setCurrentPage(1); }}
                            className="bg-stone-50 dark:bg-zinc-900 border border-stone-200 dark:border-zinc-700/80 rounded-xl px-2.5 py-1.5 text-xs font-medium text-stone-700 dark:text-zinc-300 outline-none focus:ring-2 focus:ring-rose-500/20"
                        >
                            <option value="all">Todas las categorías</option>
                            <option value="adults">Solo Adultos</option>
                            <option value="youth">Solo Jóvenes</option>
                            <option value="children">Solo Niños</option>
                        </select>
                    </div>

                    {/* Filter by Mesa */}
                    <select
                        value={tableFilter}
                        onChange={(e) => { setTableFilter(e.target.value); setCurrentPage(1); }}
                        className="bg-stone-50 dark:bg-zinc-900 border border-stone-200 dark:border-zinc-700/80 rounded-xl px-2.5 py-1.5 text-xs font-medium text-stone-700 dark:text-zinc-300 outline-none focus:ring-2 focus:ring-rose-500/20"
                    >
                        <option value="all">Todas las mesas</option>
                        <option value="assigned">Con mesa asignada</option>
                        <option value="unassigned">Sin mesa</option>
                    </select>

                    {/* Page Size Selector */}
                    <div className="flex items-center gap-1.5 text-xs text-stone-500 dark:text-zinc-400 pl-1">
                        <span>Mostrar:</span>
                        <select
                            value={pageSize}
                            onChange={(e) => { setPageSize(Number(e.target.value)); setCurrentPage(1); }}
                            className="bg-stone-50 dark:bg-zinc-900 border border-stone-200 dark:border-zinc-700/80 rounded-xl px-2 py-1.5 text-xs font-semibold text-stone-700 dark:text-zinc-300 outline-none"
                        >
                            <option value={10}>10</option>
                            <option value={25}>25</option>
                            <option value={50}>50</option>
                            <option value={100}>100</option>
                            <option value={350}>Todos</option>
                        </select>
                    </div>
                </div>
            </div>

            {/* Selection Bar (if items selected) */}
            {!readOnly && selectedGuestIds.length > 0 && (
                <div className="p-3.5 bg-gradient-to-r from-rose-50 via-[#FFF8F6] to-amber-50/70 dark:from-rose-950/40 dark:via-[#1C1216] dark:to-amber-950/30 border border-rose-200/80 dark:border-rose-800/60 rounded-2xl flex flex-wrap items-center justify-between gap-3 animate-fade-in text-xs">
                    <span className="font-bold text-rose-900 dark:text-rose-200 flex items-center gap-2">
                        <span className="w-7 h-7 rounded-lg bg-rose-500/15 text-rose-600 dark:text-rose-400 flex items-center justify-center">
                            <Users className="w-4 h-4" />
                        </span>
                        {selectedGuestIds.length} {selectedGuestIds.length === 1 ? 'invitado seleccionado' : 'invitados seleccionados'}
                    </span>
                    <div className="flex flex-wrap items-center gap-2">
                        {onMergeGuests && selectedGuestIds.length >= 2 && (
                            <button
                                type="button"
                                onClick={() => onMergeGuests(guests.filter((g) => selectedGuestIds.includes(g.id)), () => setSelectedGuestIds([]))}
                                title="Las mismas personas cargadas por separado (una fila por teléfono): una sola invitación"
                                className="px-3 py-1.5 rounded-xl bg-violet-600 text-white font-semibold hover:bg-violet-700 transition-colors flex items-center gap-1.5 cursor-pointer"
                            >
                                <Users className="w-3.5 h-3.5" />
                                <span>Unir en una invitación ({selectedGuestIds.length})</span>
                            </button>
                        )}
                        {onSendCountCorrection && (() => {
                            const confirmedSelected = guests.filter((g) => selectedGuestIds.includes(g.id) && ['confirmed', 'attended'].includes(g.status) && g.phone);
                            return confirmedSelected.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => onSendCountCorrection(confirmedSelected)}
                                    title="Disculpa con la cantidad de invitados correcta (solo ese mensaje)"
                                    className="px-3 py-1.5 rounded-xl bg-amber-500 text-white font-semibold hover:bg-amber-600 transition-colors flex items-center gap-1.5 cursor-pointer"
                                >
                                    <AlertCircle className="w-3.5 h-3.5" />
                                    <span>Cantidad correcta ({confirmedSelected.length})</span>
                                </button>
                            );
                        })()}
                        <button
                            type="button"
                            onClick={handleBulkDelete}
                            className="px-3 py-1.5 rounded-xl bg-rose-600 text-white font-semibold hover:bg-rose-700 transition-colors flex items-center gap-1.5 cursor-pointer"
                        >
                            <Trash2 className="w-3.5 h-3.5" />
                            <span>Eliminar</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setSelectedGuestIds([])}
                            className="px-3 py-1.5 rounded-xl text-stone-600 dark:text-zinc-300 hover:bg-stone-200/60 dark:hover:bg-zinc-800 font-semibold transition-colors cursor-pointer"
                        >
                            Cancelar
                        </button>
                    </div>
                </div>
            )}

            {/* Summary Bar */}
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-stone-500 dark:text-zinc-400 px-1">
                <div>
                    Mostrando{' '}
                    <strong className="text-stone-800 dark:text-zinc-200">
                        {filteredGuests.length > 0 ? (currentPage - 1) * pageSize + 1 : 0}
                    </strong>
                    {' – '}
                    <strong className="text-stone-800 dark:text-zinc-200">
                        {Math.min(currentPage * pageSize, filteredGuests.length)}
                    </strong>{' '}
                    de <strong className="text-stone-800 dark:text-zinc-200">{filteredGuests.length}</strong> invitados
                </div>
                <div className="hidden md:inline-flex items-center gap-2.5 px-3 py-1 rounded-full bg-stone-100/80 dark:bg-zinc-900 border border-stone-200/70 dark:border-zinc-800 text-[11px] text-stone-600 dark:text-zinc-300 font-medium">
                    <span>
                        <strong className="text-stone-900 dark:text-white">{summaryStats.total}</strong> invitaciones ·{' '}
                        <strong className="text-stone-900 dark:text-white">{summaryStats.people}</strong> personas
                    </span>
                    <span className="text-stone-300 dark:text-zinc-700">|</span>
                    <span>
                        {summaryStats.adults} Adultos · {summaryStats.youth} Jóvenes · {summaryStats.children} Niños
                    </span>
                </div>
            </div>

            {/* Table */}
            <div className="overflow-x-auto rounded-2xl border border-stone-200/70 dark:border-zinc-800/80">
                {filteredGuests.length === 0 ? (
                    <div className="text-center py-16 px-4 space-y-3 bg-stone-50/40 dark:bg-zinc-900/30">
                        <div className="w-14 h-14 rounded-2xl bg-stone-100 dark:bg-zinc-800/80 border border-stone-200/70 dark:border-zinc-700/70 mx-auto flex items-center justify-center text-stone-400">
                            <Search className="w-6 h-6" />
                        </div>
                        <h3 className="font-serif-luxury text-lg font-semibold text-stone-800 dark:text-zinc-100">
                            No se encontraron invitados
                        </h3>
                        <p className="text-xs text-stone-500 dark:text-zinc-400 max-w-sm mx-auto">
                            {guests.length === 0
                                ? 'Todavía no agregaste invitados. Subí un archivo Excel o agregá uno manualmente.'
                                : 'Probá ajustando el filtro seleccionado o cambiando tu búsqueda.'}
                        </p>
                    </div>
                ) : (
                    <table className="w-full text-left text-xs">
                        <thead className="bg-stone-50/90 dark:bg-zinc-900/90 text-stone-500 dark:text-zinc-400 text-[11px] uppercase tracking-wider font-semibold border-b border-stone-200/70 dark:border-zinc-800">
                            <tr>
                                <th className="p-3.5 w-10">
                                    <input
                                        type="checkbox"
                                        checked={paginatedGuests.length > 0 && paginatedGuests.every(g => selectedGuestIds.includes(g.id))}
                                        onChange={toggleSelectAllPage}
                                        className="rounded border-stone-300 dark:border-zinc-700 text-rose-600 focus:ring-rose-500 cursor-pointer"
                                    />
                                </th>
                                <th className={sortHeaderClass('name')} onClick={() => handleSort('name')}>
                                    <div className="flex items-center gap-1">
                                        <span>Invitado / Teléfono</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'name' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className={sortHeaderClass('companions')} onClick={() => handleSort('companions')}>
                                    <div className="flex items-center gap-1">
                                        <span>Acompañantes</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'companions' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className={sortHeaderClass('table_number')} onClick={() => handleSort('table_number')}>
                                    <div className="flex items-center gap-1">
                                        <span>Mesa</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'table_number' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className={sortHeaderClass('status')} onClick={() => handleSort('status')}>
                                    <div className="flex items-center gap-1">
                                        <span>Asistencia</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'status' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className={sortHeaderClass('category')} onClick={() => handleSort('category')}>
                                    <div className="flex items-center gap-1">
                                        <span>Categoría</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'category' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className={sortHeaderClass('passes')} onClick={() => handleSort('passes')}>
                                    <div className="flex items-center gap-1">
                                        <span>Personas</span>
                                        <ArrowUpDown className={`w-3 h-3 ${sortField === 'passes' ? 'text-rose-500 dark:text-amber-300' : 'text-stone-400'}`} />
                                    </div>
                                </th>
                                <th className="p-3.5">WhatsApp</th>
                                <th className="p-3.5">Detalles / Dieta</th>
                                <th className="p-3.5 text-right">Acciones</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-stone-100 dark:divide-zinc-800/70 font-medium bg-white dark:bg-[#141012]">
                            {paginatedGuests.map(guest => {
                                const statusClass = STATUS_SELECT_STYLES[guest.status] || STATUS_SELECT_STYLES.pending;
                                return (
                                    <tr
                                        key={guest.id}
                                        className={`hover:bg-stone-50/90 dark:hover:bg-zinc-900/60 transition-colors ${
                                            selectedGuestIds.includes(guest.id) ? 'bg-rose-50/50 dark:bg-rose-950/20' : ''
                                        }`}
                                    >
                                        {/* Selection */}
                                        <td className="p-3.5">
                                            <input
                                                type="checkbox"
                                                checked={selectedGuestIds.includes(guest.id)}
                                                onChange={() => toggleSelectGuest(guest.id)}
                                                className="rounded border-stone-300 dark:border-zinc-700 text-rose-600 focus:ring-rose-500 cursor-pointer"
                                            />
                                        </td>

                                        {/* Name & Phone */}
                                        <td className="p-3.5">
                                            <div className="font-bold text-sm text-stone-900 dark:text-white leading-snug">
                                                {guest.name}
                                            </div>
                                            <div className="text-[11px] text-stone-500 dark:text-zinc-400 font-mono flex items-center gap-1.5 mt-0.5">
                                                <span>{guest.phone}</span>
                                            </div>
                                            {guest.document_number && (
                                                <div className="text-[11px] text-indigo-700 dark:text-indigo-300 font-mono mt-0.5">
                                                    CI: {guest.document_number}
                                                </div>
                                            )}
                                            {guest.alt_phones && (
                                                <div
                                                    className="text-[11px] text-stone-400 font-mono mt-0.5"
                                                    title="Otros números de la misma invitación: se reconocen, pero los mensajes van solo al principal"
                                                >
                                                    + {guest.alt_phones.split(',').join(', ')}
                                                </div>
                                            )}
                                        </td>

                                        {/* Acompañantes */}
                                        <td className="p-3.5">
                                            {(() => {
                                                let companionList = [];
                                                if (guest.members && guest.members.length > 0) {
                                                    companionList = guest.members
                                                        .filter(m => m.name)
                                                        .map(m => ({ name: m.name, document_number: m.document_number || '' }));
                                                }
                                                if (companionList.length === 0 && guest.companions) {
                                                    companionList = guest.companions
                                                        .split(/[\n\r,;]+/)
                                                        .map(s => s.trim())
                                                        .filter(Boolean)
                                                        .map(name => ({ name, document_number: '' }));
                                                }

                                                if (companionList.length === 0) {
                                                    return (
                                                        <span className="text-stone-400 dark:text-zinc-500 text-xs italic">
                                                            Sin acompañantes
                                                        </span>
                                                    );
                                                }

                                                return (
                                                    <div className="flex flex-wrap items-center gap-1.5 max-w-[280px]">
                                                        {companionList.map((comp, idx) => (
                                                            <span
                                                                key={idx}
                                                                className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-lg text-[11px] font-medium bg-stone-100 dark:bg-zinc-800/90 text-stone-700 dark:text-zinc-200 border border-stone-200/70 dark:border-zinc-700/70"
                                                                title={comp.document_number ? `${comp.name} · CI: ${comp.document_number}` : comp.name}
                                                            >
                                                                <User className="w-3 h-3 text-stone-400 shrink-0" />
                                                                <span className="truncate max-w-[160px]">{comp.name}</span>
                                                                {comp.document_number && (
                                                                    <span className="text-[10px] font-mono text-indigo-700 dark:text-indigo-300 shrink-0">
                                                                        · CI {comp.document_number}
                                                                    </span>
                                                                )}
                                                            </span>
                                                        ))}
                                                    </div>
                                                );
                                            })()}
                                        </td>

                                        {/* Table Number */}
                                        <td className="p-3.5">
                                            {guest.table_number ? (
                                                <span className="inline-flex items-center gap-1 text-xs font-bold text-amber-800 dark:text-amber-300 bg-amber-50 dark:bg-amber-950/50 px-2.5 py-1 rounded-xl border border-amber-200/80 dark:border-amber-800/60">
                                                    {guest.table_number}
                                                </span>
                                            ) : (
                                                <span className="text-stone-400 dark:text-zinc-500 text-xs italic">Sin mesa</span>
                                            )}
                                        </td>

                                        {/* Status Badge & Quick Change */}
                                        <td className="p-3.5">
                                            {readOnly ? (
                                                <span className={`inline-flex items-center px-2.5 py-1 rounded-xl text-[11px] font-bold border ${statusClass}`}>
                                                    {guest.status === 'attended' ? '🟢 Ingresó'
                                                        : guest.status === 'confirmed' ? '✅ Confirmado'
                                                        : guest.status === 'declined' ? '❌ Rechazado'
                                                        : '⏳ Pendiente'}
                                                </span>
                                            ) : (
                                                <select
                                                    value={guest.status}
                                                    onChange={(e) => onUpdateGuest(guest.id, { status: e.target.value })}
                                                    className={`px-2.5 py-1 rounded-xl border text-[11px] font-bold cursor-pointer outline-none focus:ring-2 focus:ring-rose-500/20 transition-colors ${statusClass}`}
                                                >
                                                    <option value="pending">⏳ Pendiente</option>
                                                    <option value="confirmed">✅ Confirmado</option>
                                                    <option value="declined">❌ Rechazado</option>
                                                </select>
                                            )}
                                        </td>

                                        {/* Category */}
                                        <td className="p-3.5">
                                            {(() => {
                                                const types = [
                                                    ['adults', '👤', 'Adulto', 'Adultos', 'text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-950/50 border-indigo-200/70 dark:border-indigo-800/60'],
                                                    ['youth', '⚡', 'Joven', 'Jóvenes', 'text-violet-700 dark:text-violet-300 bg-violet-50 dark:bg-violet-950/50 border-violet-200/70 dark:border-violet-800/60'],
                                                    ['children', '👶', 'Niño', 'Niños', 'text-teal-700 dark:text-teal-300 bg-teal-50 dark:bg-teal-950/50 border-teal-200/70 dark:border-teal-800/60'],
                                                ].filter(([key]) => (guest[key] || 0) > 0);
                                                const mixed = types.length > 1;
                                                return (
                                                    <div className="flex flex-wrap items-center gap-1">
                                                        {types.map(([key, icon, one, many, cls]) => (
                                                            <span key={key} className={`inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-lg border ${cls}`}>
                                                                {icon} {mixed ? `${guest[key]} ${guest[key] > 1 ? many : one}` : (guest[key] > 1 ? many : one)}
                                                            </span>
                                                        ))}
                                                    </div>
                                                );
                                            })()}
                                        </td>

                                        {/* People of the invitation */}
                                        <td className="p-3.5">
                                            <div className="flex items-baseline gap-1">
                                                <span className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-white leading-none">
                                                    {Math.max(1, guest.passes || 1)}
                                                </span>
                                                <span className="text-[11px] text-stone-500 dark:text-zinc-400">
                                                    {Math.max(1, guest.passes || 1) === 1 ? 'persona' : 'personas'}
                                                </span>
                                            </div>
                                            {['confirmed', 'attended'].includes(guest.status) && guest.confirmed_passes > 0 && guest.confirmed_passes !== guest.passes && (
                                                <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 mt-0.5" title="Lo que respondió el invitado: el pase QR es para esta cantidad">
                                                    ✅ Confirmaron {guest.confirmed_passes}
                                                </div>
                                            )}
                                            {guest.pending_correction_from != null && guest.status !== 'declined' && (
                                                <div className="text-[11px] font-semibold text-rose-600 dark:text-rose-400 mt-0.5" title="Recibió la invitación o confirmó con la cantidad anterior">
                                                    ⚠️ Antes {guest.pending_correction_from}: falta avisar ({['confirmed', 'attended'].includes(guest.status) ? 'cantidad correcta' : 'recordatorio'})
                                                </div>
                                            )}
                                        </td>

                                        {/* WhatsApp Status */}
                                        <td className="p-3.5">
                                            {guest.whatsapp_status === 'sent' ? (
                                                <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-400 border border-emerald-200/70 dark:border-emerald-800/50">
                                                    <CheckCircle2 className="w-3 h-3" /> Enviado
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-medium bg-stone-100 dark:bg-zinc-800/80 text-stone-500 dark:text-zinc-400">
                                                    <Clock className="w-3 h-3" /> Sin enviar
                                                </span>
                                            )}
                                            {guest.location_notice && guest.location_notice === (event?.location || '').trim() && (
                                                <div className="mt-1 flex items-center gap-1 text-[10px] font-semibold text-rose-600 dark:text-rose-400 whitespace-nowrap" title={`Se le avisó por WhatsApp: ${guest.location_notice}`}>
                                                    <MapPin className="w-3 h-3" /> Ubicación avisada
                                                </div>
                                            )}
                                        </td>

                                        {/* Notes / Dietary */}
                                        <td className="p-3.5 max-w-xs">
                                            {guest.dietary_restrictions && (
                                                <div className="inline-flex items-center gap-1 text-[11px] font-semibold text-amber-800 dark:text-amber-300 bg-amber-50 dark:bg-amber-950/40 px-2 py-0.5 rounded-lg mb-1 border border-amber-200/60 dark:border-amber-800/50">
                                                    <Utensils className="w-3 h-3" /> {guest.dietary_restrictions}
                                                </div>
                                            )}
                                            {guest.notes && (
                                                <div className="text-[11px] text-stone-500 dark:text-zinc-400 truncate">
                                                    {guest.notes}
                                                </div>
                                            )}
                                            {!guest.dietary_restrictions && !guest.notes && (
                                                <span className="text-stone-300 dark:text-zinc-600">—</span>
                                            )}
                                        </td>

                                        {/* Actions */}
                                        <td className="p-3.5 text-right">
                                            {!readOnly && (
                                                <div className="flex items-center justify-end gap-1">
                                                    {onEditGuest && (
                                                        <button
                                                            type="button"
                                                            onClick={() => onEditGuest(guest)}
                                                            className="p-2 rounded-xl text-stone-500 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-indigo-50 dark:hover:bg-indigo-950/30 transition-colors cursor-pointer"
                                                            title="Editar invitado"
                                                        >
                                                            <Pencil className="w-4 h-4" />
                                                        </button>
                                                    )}

                                                    {onSendReminder && canRemind(event, guest) && (
                                                        <button
                                                            type="button"
                                                            onClick={() => onSendReminder(guest)}
                                                            className="p-2 rounded-xl text-stone-500 hover:text-amber-600 dark:hover:text-amber-400 hover:bg-amber-50 dark:hover:bg-amber-950/30 transition-colors cursor-pointer"
                                                            title={usesExternalInvitation(event) ? 'Recordarle que responda o mande el dato que falta, con el link de la invitación' : 'Enviar recordatorio (con la cantidad de lugares actual)'}
                                                        >
                                                            <BellRing className="w-4 h-4" />
                                                        </button>
                                                    )}

                                                    {onSendCountCorrection && ['confirmed', 'attended'].includes(guest.status) && guest.phone && (
                                                        <button
                                                            type="button"
                                                            onClick={() => onSendCountCorrection([guest])}
                                                            className="p-2 rounded-xl text-stone-500 hover:text-amber-600 dark:hover:text-amber-400 hover:bg-amber-50 dark:hover:bg-amber-950/30 transition-colors cursor-pointer"
                                                            title="Enviar disculpa con la cantidad correcta"
                                                        >
                                                            <AlertCircle className="w-4 h-4" />
                                                        </button>
                                                    )}

                                                    {onResendQr && ['confirmed', 'attended'].includes(guest.status) && guest.phone && (
                                                        <button
                                                            type="button"
                                                            onClick={() => onResendQr(guest)}
                                                            className="p-2 rounded-xl text-stone-500 hover:text-emerald-600 dark:hover:text-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-950/30 transition-colors cursor-pointer"
                                                            title="Reenviar pase QR por WhatsApp"
                                                        >
                                                            <QrCode className="w-4 h-4" />
                                                        </button>
                                                    )}

                                                    <button
                                                        type="button"
                                                        onClick={() => handleCopyLink(guest.token)}
                                                        className="p-2 rounded-xl text-stone-500 hover:text-stone-900 dark:hover:text-white hover:bg-stone-100 dark:hover:bg-zinc-800 transition-colors cursor-pointer"
                                                        title="Copiar link de confirmación para este invitado"
                                                    >
                                                        {copiedToken === guest.token ? (
                                                            <Check className="w-4 h-4 text-emerald-500" />
                                                        ) : (
                                                            <Copy className="w-4 h-4" />
                                                        )}
                                                    </button>

                                                    <button
                                                        type="button"
                                                        onClick={() => onDeleteGuest(guest.id)}
                                                        className="p-2 rounded-xl text-stone-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/30 transition-colors cursor-pointer"
                                                        title="Eliminar invitado"
                                                    >
                                                        <Trash2 className="w-4 h-4" />
                                                    </button>
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>

            {/* Pagination Controls */}
            {filteredGuests.length > 0 && totalPages > 1 && (
                <div className="flex flex-col sm:flex-row items-center justify-between gap-4 pt-4 border-t border-stone-100 dark:border-zinc-800/80">
                    <div className="text-xs text-stone-500 dark:text-zinc-400 font-medium">
                        Página <strong className="text-stone-800 dark:text-white">{currentPage}</strong> de{' '}
                        <strong className="text-stone-800 dark:text-white">{totalPages}</strong>
                    </div>

                    <div className="flex items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => setCurrentPage(prev => Math.max(1, prev - 1))}
                            disabled={currentPage === 1}
                            className="p-2 rounded-xl border border-stone-200 dark:border-zinc-700 hover:bg-stone-100 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-300 disabled:opacity-40 disabled:cursor-not-allowed transition-colors cursor-pointer"
                        >
                            <ChevronLeft className="w-4 h-4" />
                        </button>

                        <div className="flex items-center gap-1 max-w-[220px] overflow-x-auto">
                            {Array.from({ length: totalPages }, (_, i) => i + 1).map(page => (
                                <button
                                    key={page}
                                    type="button"
                                    onClick={() => setCurrentPage(page)}
                                    className={`w-8 h-8 rounded-xl text-xs font-semibold transition-all cursor-pointer ${
                                        currentPage === page
                                            ? 'bg-[#2B1820] text-amber-100 dark:bg-amber-200 dark:text-[#1B1015] shadow-sm'
                                            : 'text-stone-600 dark:text-zinc-400 hover:bg-stone-100 dark:hover:bg-zinc-800'
                                    }`}
                                >
                                    {page}
                                </button>
                            ))}
                        </div>

                        <button
                            type="button"
                            onClick={() => setCurrentPage(prev => Math.min(totalPages, prev + 1))}
                            disabled={currentPage === totalPages}
                            className="p-2 rounded-xl border border-stone-200 dark:border-zinc-700 hover:bg-stone-100 dark:hover:bg-zinc-800 text-stone-700 dark:text-zinc-300 disabled:opacity-40 disabled:cursor-not-allowed transition-colors cursor-pointer"
                        >
                            <ChevronRight className="w-4 h-4" />
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
