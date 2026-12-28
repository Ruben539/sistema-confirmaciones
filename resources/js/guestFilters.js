// Filters of the guest list (GuestList.jsx). Kept apart from the component so counts and list use the same rules.
export const NO_FILTERS = { search: '', status: 'all', whatsapp: 'all', category: 'all', table: 'all', detail: 'all' };

// "Pérez" is found with "perez"
const plain = (value) => String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
const digits = (value) => String(value ?? '').replace(/\D/g, '');

// Same answers GuestController counts as "no restriction"
const NO_DIET = ['', 'ninguna', 'ninguno', 'sin restricciones', 'normal', 'no'];
const isAttending = (g) => ['confirmed', 'attended'].includes(g.status);

const STATUS = {
    confirmed: isAttending, // who already came in had confirmed
    attended: (g) => g.status === 'attended',
    pending: (g) => g.status === 'pending',
    declined: (g) => g.status === 'declined',
};

const WHATSAPP = {
    not_sent: (g) => g.whatsapp_status !== 'sent',
    sent: (g) => g.whatsapp_status === 'sent',
};

export const CATEGORIES = [
    ['adults', 'Con adultos', (g) => (g.adults || 0) > 0],
    ['youth', 'Con jóvenes', (g) => (g.youth || 0) > 0],
    ['children', 'Con niños', (g) => (g.children || 0) > 0],
];

export const DETAILS = [
    ['diet', 'Con restricción alimentaria', (g) => !NO_DIET.includes(plain(g.dietary_restrictions))],
    ['no_document', 'Sin cédula', (g) => !plain(g.document_number)],
    ['no_phone', 'Sin teléfono', (g) => !digits(g.phone)],
    ['correction', 'Falta avisar cantidad', (g) => g.pending_correction_from != null && g.status !== 'declined'],
    ['notes', 'Con notas', (g) => Boolean(plain(g.notes))],
];

const ruleOf = (list, key) => list.find(([k]) => k === key)?.[2];

const matchesSearch = (g, search) => {
    const term = plain(search);
    if (!term) return true;
    const people = Array.isArray(g.members) ? g.members : [];
    const texts = [g.name, g.phone, g.alt_phones, g.document_number, g.table_number, g.notes, g.companions, ...people.flatMap((m) => [m.name, m.document_number])];
    if (texts.some((text) => plain(text).includes(term))) return true;

    // "0981 123-456" finds 595981123456, and "1.234.567" finds 1234567
    if (!/^[\d\s.+()-]+$/.test(term)) return false;
    const number = digits(term).replace(/^0+/, '');
    return number.length >= 3 && [g.phone, g.alt_phones, g.document_number, ...people.map((m) => m.document_number)].some((n) => digits(n).includes(number));
};

const CHECKS = {
    search: matchesSearch,
    status: (g, value) => STATUS[value]?.(g) ?? true,
    whatsapp: (g, value) => WHATSAPP[value]?.(g) ?? true,
    category: (g, value) => ruleOf(CATEGORIES, value)?.(g) ?? true,
    // 'table:' + number: a table could be named "assigned"
    table: (g, value) => value === 'assigned' ? Boolean(g.table_number)
        : value === 'unassigned' ? !g.table_number
        : value.startsWith('table:') ? String(g.table_number ?? '') === value.slice(6)
        : true,
    detail: (g, value) => ruleOf(DETAILS, value)?.(g) ?? true,
};

export const applyFilters = (guests, filters) => guests.filter((g) => Object.keys(CHECKS).every((key) => CHECKS[key](g, filters[key])));

// The rows left by the other filters: what each option of that filter counts on
export const withoutFilter = (guests, filters, key) => applyFilters(guests, { ...filters, [key]: 'all' });

export const countValue = (rows, key, value) => rows.filter((g) => CHECKS[key](g, value)).length;

export const tablesOf = (guests) => [...new Set(guests.map((g) => g.table_number).filter(Boolean).map(String))]
    .sort((a, b) => a.localeCompare(b, 'es', { numeric: true }));
