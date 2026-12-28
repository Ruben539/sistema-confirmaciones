import './bootstrap';
import React, { useState, useEffect, useRef } from 'react';
import { createRoot } from 'react-dom/client';
import { apiFetch } from './api';
import { canRemind, usesExternalInvitation } from './externalInvitation';
import Sidebar from './components/Sidebar';
import Navbar from './components/Navbar';
import StatsCards from './components/StatsCards';
import HelpAssistant from './components/HelpAssistant';
import GuestList from './components/GuestList';
import ExcelUploadModal from './components/ExcelUploadModal';
import AddGuestModal from './components/AddGuestModal';
import EventSettingsModal from './components/EventSettingsModal';
import WhatsAppBulkModal from './components/WhatsAppBulkModal';
import SendProgress, { SendBar, sendDetail, sendLabel } from './components/SendProgress';
import CreateEventModal from './components/CreateEventModal';
import PlannersManagement from './components/PlannersManagement';
import EventsManagement from './components/EventsManagement';
import ConfirmModal from './components/ConfirmModal';
import TableDistribution from './components/TableDistribution';
import PlanUpgradeChatbotModal from './components/PlanUpgradeChatbotModal';
import EventTiming from './components/EventTiming';
import EventTypesManagement from './components/EventTypesManagement';
import HostessesManagement from './components/HostessesManagement';
import AppReleases from './components/AppReleases';
import MessagesInbox from './components/MessagesInbox';
import SendReviewModal from './components/SendReviewModal';
import LocationNoticeModal from './components/LocationNoticeModal';
import WhatsAppWeb from './components/WhatsAppWeb';
import AiListAssistant from './components/AiListAssistant';
import BraceletsPanel from './components/BraceletsPanel';
import EventInteractivePanel from './components/EventInteractivePanel';
import CasitaModule from './components/casita/CasitaModule';
import { usePendingContracts } from './components/ContractPanel';
import { buildDemoInvitation } from './demoInvitation';
import LiveProjectionScreen from './components/LiveProjectionScreen';
import PublicDedicationPage from './components/PublicDedicationPage';
import LiveBroadcastCamera from './pages/LiveBroadcastCamera';
import GuestRsvp from './pages/GuestRsvp';
import Login from './pages/Login';

// How often the panel checks whether the active event changed (see EventChangesController)
const LIVE_REFRESH_MS = 5000;
import { FileSpreadsheet, Heart, Sparkles, Plus, Calendar, MapPin, ShieldCheck, UserCheck, Users, X } from 'lucide-react';

function Dashboard({ user, onLogout }) {
    const [events, setEvents] = useState([]);
    const [activeEvent, setActiveEvent] = useState(null);
    const [guests, setGuests] = useState([]);
    const [stats, setStats] = useState(null);
    const [loading, setLoading] = useState(true);
    const isHostess = user?.role === 'hostess';
    const isEventActive = activeEvent ? (activeEvent.is_active !== false) : true;
    // Confirmation chatbot on? While it's off only the "WhatsApp" module sends (manual messages)
    const botOn = user?.whatsapp_automation === true;
    // Anfitriona: her only screen is the guest list of her assigned events
    const [activeTab, setActiveTab] = useState(isHostess ? 'guests' : 'dashboard');
    const isEventView = ['dashboard', 'guests', 'bracelets', 'tables', 'timing', 'invitation', 'ai-list', 'whatsapp', 'messages'].includes(activeTab);

    useEffect(() => {
        if (isHostess && !['guests', 'bracelets', 'app'].includes(activeTab)) setActiveTab('guests');
    }, [isHostess, activeTab]);

    // New mobile app version not downloaded / dismissed yet (planners and hostesses)
    const [appUpdate, setAppUpdate] = useState({ has_update: false, latest: null });
    const loadAppUpdate = async () => {
        const { ok, json } = await apiFetch('/api/app-releases');
        if (ok && json) setAppUpdate({ has_update: Boolean(json.has_update), latest: json.latest });
    };
    useEffect(() => {
        loadAppUpdate();
    }, []);
    const dismissAppUpdate = async () => {
        setAppUpdate((prev) => ({ ...prev, has_update: false }));
        await apiFetch('/api/app-releases/seen', { method: 'POST' });
    };
    // Unread WhatsApp messages of the active event (badge in the sidebar)
    const [unreadMessages, setUnreadMessages] = useState(0);
    // Background sends of the active event (they run on the server: shown here even with the modal closed)
    const [bulkProgress, setBulkProgress] = useState(null);
    const [bulkTick, setBulkTick] = useState(0);
    const [sendsHidden, setSendsHidden] = useState(false);
    const sends = bulkProgress?.sends || [];
    const activeSends = sends.filter((s) => s.active);
    const showsSends = ['dashboard', 'guests'].includes(activeTab);
    const stopSends = async () => {
        if (!window.confirm('¿Detener los envíos en curso? Los mensajes que todavía no salieron no se enviarán.')) return;
        const { ok, json } = await apiFetch(`/api/events/${activeEvent.id}/cancel-bulk-queue`, { method: 'POST' });
        showToast(json?.message || (ok ? 'Envíos detenidos.' : 'No se pudieron detener los envíos.'));
        setBulkTick((t) => t + 1);
    };
    // Live refresh: one light request every few seconds says whether the guest list or the conversations of
    // the active event changed (confirmations, ID numbers, check-ins, messages in or out); only then the
    // screens reload. Paused while the tab is hidden, checked again as soon as it is visible.
    const [messagesVersion, setMessagesVersion] = useState(null);
    useEffect(() => {
        if (!activeEvent?.id) {
            setUnreadMessages(0);
            return;
        }
        const eventId = activeEvent.id;
        let last = null;
        let busy = false;
        let stopped = false;
        const check = async () => {
            if (busy || document.hidden) return;
            busy = true;
            try {
                const { ok, json } = await apiFetch(`/api/events/${eventId}/changes`);
                if (stopped || !ok || !json) return;
                if (last && json.guests !== last.guests) loadGuests(eventId);
                if (!last || json.messages !== last.messages) setMessagesVersion(json.messages);
                setUnreadMessages(isHostess ? 0 : (json.unread || 0));
                last = json;
            } catch (err) {
                // Network hiccup: the next check tries again
            } finally {
                busy = false;
            }
        };
        check();
        const timer = setInterval(check, LIVE_REFRESH_MS);
        const onVisible = () => { if (!document.hidden) check(); };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            stopped = true;
            clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [activeEvent?.id, isHostess]);
    useEffect(() => {
        if (isHostess || !activeEvent?.id) {
            setBulkProgress(null);
            return;
        }
        const eventId = activeEvent.id;
        let lastSent = null;
        let timer = null;
        let stopped = false;
        setSendsHidden(false);
        const load = async () => {
            let running = false;
            try {
                const { ok, json } = await apiFetch(`/api/events/${eventId}/bulk-status`);
                if (stopped) return;
                if (ok && json) {
                    running = json.active;
                    setBulkProgress(json.sends?.length ? json : null);
                    // New messages went out: refresh the list (sent marks, reminders)
                    const sent = (json.sends || []).reduce((n, s) => n + s.sent, 0);
                    if (lastSent !== null && sent !== lastSent) loadGuests(eventId);
                    lastSent = sent;
                }
            } catch (err) {
                // Network hiccup: the next check tries again
            }
            // Often while something is going out, so the percentage moves
            if (!stopped) timer = setTimeout(load, running ? 5000 : 20000);
        };
        setBulkProgress(null);
        load();
        return () => {
            stopped = true;
            clearTimeout(timer);
        };
    }, [activeEvent?.id, isHostess, bulkTick]);

    const [toastMessage, setToastMessage] = useState(null);
    const [preselectedPlannerId, setPreselectedPlannerId] = useState(null);
    const [pendingRequestsCount, setPendingRequestsCount] = useState(0);
    // Upcoming events without a signed contract (admin only): counters in the sidebar
    const pendingContracts = usePendingContracts(user?.role === 'admin');

    // Modals
    const [isExcelModalOpen, setIsExcelModalOpen] = useState(false);
    const [isAddModalOpen, setIsAddModalOpen] = useState(false);
    const [isSettingsModalOpen, setIsSettingsModalOpen] = useState(false);
    const [isWhatsAppModalOpen, setIsWhatsAppModalOpen] = useState(false);
    const [isCreateEventModalOpen, setIsCreateEventModalOpen] = useState(false);
    const [isChatbotUpgradeOpen, setIsChatbotUpgradeOpen] = useState(false);
    const [editingEvent, setEditingEvent] = useState(null);
    const [editingGuest, setEditingGuest] = useState(null);
    const [confirmModal, setConfirmModal] = useState({ isOpen: false, title: '', message: '', onConfirm: null, variant: 'danger', confirmText: 'Confirmar' });

    const [theme, setTheme] = useState(() => {
        return localStorage.getItem('theme') || 'dark';
    });

    useEffect(() => {
        if (theme === 'dark') {
            document.documentElement.classList.add('dark');
            if (document.body) document.body.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
            if (document.body) document.body.classList.remove('dark');
        }
        localStorage.setItem('theme', theme);
    }, [theme]);

    const handleToggleTheme = () => {
        setTheme(prev => prev === 'dark' ? 'light' : 'dark');
    };

    useEffect(() => {
        loadEvents();
        if (user?.role === 'admin') {
            fetchPendingRequests();
        }
    }, [user]);

    const fetchPendingRequests = async () => {
        try {
            const { ok, json } = await apiFetch('/api/plan-requests');
            if (ok && json && typeof json.pending_count === 'number') {
                setPendingRequestsCount(json.pending_count);
            }
        } catch (e) {
            console.error(e);
        }
    };

    const showToast = (msg) => {
        setToastMessage(msg);
        setTimeout(() => setToastMessage(null), 4000);
    };

    const loadEvents = async (selectedId = null) => {
        setLoading(true);
        try {
            const { ok, json } = await apiFetch('/api/event');
            const loadedEvents = (ok && json?.events) ? json.events : [];
            setEvents(loadedEvents);

            let selected = null;
            if (selectedId) {
                selected = loadedEvents.find(e => e.id === selectedId);
            }
            if (!selected && loadedEvents.length > 0) {
                const today = new Date().toISOString().split('T')[0];
                selected = loadedEvents.find(e => (e.status === 'active' || !e.status) && (!e.event_date || e.event_date >= today))
                    || loadedEvents.find(e => e.status === 'active' || !e.status)
                    || loadedEvents[0];
            }

            setActiveEvent(selected);
            if (selected) {
                loadGuests(selected.id);
            } else {
                setGuests([]);
                setStats(null);
            }
        } catch (err) {
            console.error(err);
        } finally {
            setLoading(false);
        }
    };

    // The event on screen now, for what ends after a while
    const activeEventIdRef = useRef(null);
    activeEventIdRef.current = activeEvent?.id ?? null;

    const loadGuests = async (eventId) => {
        try {
            const { ok, json } = await apiFetch(`/api/events/${eventId}/guests`);
            if (ok && json) {
                setGuests(json.guests || []);
                setStats(json.stats || null);
            }
        } catch (err) {
            console.error(err);
        }
    };

    const handleSelectEvent = (ev) => {
        setActiveEvent(ev);
        loadGuests(ev.id);
    };

    const handleSaveEvent = async (id, updatedFields) => {
        try {
            const { ok, json } = await apiFetch(`/api/event/${id}`, {
                method: 'PUT',
                body: JSON.stringify(updatedFields)
            });
            if (ok && json?.event) {
                setActiveEvent(json.event);
                loadEvents(id);
                showToast('Configuración del evento guardada con éxito.');
                return null;
            }
            return json?.message || 'No se pudo guardar la configuración del evento.';
        } catch (err) {
            console.error(err);
            return 'Error al comunicarse con el servidor.';
        }
    };

    const handleUpdateGuest = async (guestId, fields) => {
        try {
            const { ok } = await apiFetch(`/api/guests/${guestId}`, {
                method: 'PUT',
                body: JSON.stringify(fields)
            });
            if (ok && activeEvent) {
                loadGuests(activeEvent.id);
                showToast('Invitado actualizado correctamente.');
            }
        } catch (err) {
            console.error(err);
        }
    };

    // Reminder to a guest who got the invitation but didn't answer (says the corrected number of places)
    const handleSendReminder = (guest) => {
        openReminderReview([guest], {
            title: `Recordatorio a ${guest.name}`,
            description: usesExternalInvitation(activeEvent)
                ? 'Le pide que responda o mande el dato que falta y le recuerda el link de la invitación. Podés editar el texto antes de enviarlo.'
                : 'Le pide que confirme e indica la cantidad de lugares actual. Podés editar el texto antes de enviarlo.',
            confirmLabel: 'Enviar recordatorio',
            send: async (ids, text) => {
                if (!ids.includes(guest.id)) return;
                const { json } = await apiFetch(`/api/guests/${guest.id}/reminder`, { method: 'POST', body: JSON.stringify({ text }) });
                showToast(json?.message || 'No se pudo programar el recordatorio.');
            },
        });
    };

    // Review window before bulk sends: who gets it, what, and how the message looks
    const [sendReview, setSendReview] = useState(null);
    // "The location was wrong": change it and tell the confirmed / pending guests
    const [isLocationModalOpen, setIsLocationModalOpen] = useState(false);

    const firstName = (g) => (g.name || '').trim().split(' ')[0];
    const peopleText = (n) => `${n} ${n === 1 ? 'persona' : 'personas'}`;
    const hostsText = () => activeEvent?.couple_names || activeEvent?.title || '';

    // Same texts the server sends (GuestMessages::countCorrection / reminder)
    const apologyPreview = (g) => {
        const places = Math.max(1, g.passes || 1);
        let text = `¡Hola, ${firstName(g)}! 🙏 Te pedimos disculpas por la confusión: revisamos la lista de invitados de la celebración de ${hostsText()} y tu invitación es para *${peopleText(places)}*.`;
        if (g.confirmed_passes > 0 && g.confirmed_passes !== places) {
            text += activeEvent?.has_digital_invitation
                ? `\n\nTenemos confirmadas *${g.confirmed_passes}*. Si cambia, podés actualizar tu respuesta desde tu invitación web: ${window.location.origin}/confirmar/${g.token}`
                : `\n\nTenemos confirmadas *${g.confirmed_passes}*. Si cambia, respondé este mensaje y lo actualizamos.`;
        }
        return `${text}\n\nTu pase de ingreso sigue siendo el mismo. ¡Gracias por tu comprensión! 💛`;
    };
    const reminderPreview = (g) => {
        const hosts = hostsText();
        const plural = /\s(y|e)\s|&|,/i.test(hosts);
        const deadline = activeEvent?.rsvp_deadline_effective
            ? new Date(`${activeEvent.rsvp_deadline_effective}T12:00:00`).toLocaleDateString('es-ES', { day: 'numeric', month: 'long' })
            : '';
        return `¡Hola ${g.name}! 👋 💌 ${hosts} todavía ${plural ? 'esperan' : 'espera'} tu respuesta para su celebración, ¡y nos encantaría contar con vos!`
            + (deadline ? `\n\n⏰ Podés confirmar hasta el ${deadline}.` : '')
            + `\n📍 ${activeEvent?.location || ''}`
            + `\n\n🎟️ Lugares reservados: *${peopleText(Math.max(1, g.passes || 1))}*`
            + (activeEvent?.has_digital_invitation
                ? `\n\n💌 Ingresá a tu invitación web para confirmar tu asistencia:\n${window.location.origin}/confirmar/${g.token}`
                : '\n\nRespondé este mensaje con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder');
    };

    // Guests told a number of people that later changed (corrected list / edited): reminder or apology
    const handleSendCorrections = () => {
        if (!activeEvent) return;
        const list = guests.filter((g) => g.pending_correction_from != null && g.status !== 'declined' && g.phone);
        setSendReview({
            title: `Enviar correcciones (${list.length})`,
            description: 'Invitados a los que les cambió la cantidad después de recibir la invitación o confirmar. Los que no respondieron reciben un recordatorio con los lugares corregidos; los confirmados, una disculpa con la cantidad correcta (su QR no cambia).',
            confirmLabel: 'Enviar correcciones',
            items: list.map((g) => {
                const confirmed = ['confirmed', 'attended'].includes(g.status);
                return {
                    id: g.id,
                    name: g.name,
                    phone: g.phone,
                    detail: `antes ${g.pending_correction_from} → ahora ${peopleText(Math.max(1, g.passes || 1))}`,
                    tag: confirmed ? 'Disculpa' : 'Recordatorio',
                    tagClass: confirmed ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700',
                    preview: confirmed ? apologyPreview(g) : reminderPreview(g),
                };
            }),
            onConfirm: async (ids) => {
                const { json } = await apiFetch(`/api/events/${activeEvent.id}/send-corrections`, { method: 'POST', body: JSON.stringify({ guest_ids: ids }) });
                showToast(json?.message || 'No se pudieron programar las correcciones.');
                setSendReview(null);
                setBulkTick((t) => t + 1);
                loadGuests(activeEvent.id);
            },
        });
    };

    // Apology with the right number of people, only that message (to confirmed guests)
    const handleSendCountCorrection = (list) => {
        if (!activeEvent || !list.length) return;
        setSendReview({
            title: `Enviar cantidad correcta (${list.length})`,
            description: 'Solo este mensaje de disculpa con la cantidad de invitados correcta. No se reenvía el QR (sigue siendo el mismo).',
            confirmLabel: 'Enviar',
            items: list.map((g) => ({
                id: g.id,
                name: g.name,
                phone: g.phone,
                detail: peopleText(Math.max(1, g.passes || 1)) + (g.confirmed_passes > 0 && g.confirmed_passes !== g.passes ? ` · confirmaron ${g.confirmed_passes}` : ''),
                tag: 'Disculpa',
                tagClass: 'bg-emerald-100 text-emerald-700',
                preview: apologyPreview(g),
            })),
            onConfirm: async (ids) => {
                const { json } = await apiFetch(`/api/events/${activeEvent.id}/send-count-correction`, { method: 'POST', body: JSON.stringify({ guest_ids: ids }) });
                showToast(json?.message || 'No se pudo programar la corrección.');
                setSendReview(null);
                setBulkTick((t) => t + 1);
            },
        });
    };

    // The same people loaded once per phone: ONE invitation (messages once; any of the numbers is recognized)
    const handleMergeGuests = async (list, onDone) => {
        if (!activeEvent || list.length < 2) return;
        const totals = list.map((g) => Math.max(1, g.passes || 1));
        const suggested = totals.every((n) => n === totals[0]) && totals[0] > 1 ? totals[0] : totals.reduce((a, b) => a + b, 0);
        const holder = list.find((g) => ['confirmed', 'attended'].includes(g.status)) || list[0];
        const answer = window.prompt(
            `Unir en una sola invitación:\n${list.map((g) => `• ${g.name} (${g.phone}) — ${g.passes || 1}`).join('\n')}\n\nQueda a nombre de "${holder.name}" y los mensajes van solo a ${holder.phone}; los otros números se reconocen como la misma invitación.\n\n¿Para cuántas personas es en total?`,
            String(suggested)
        );
        if (answer === null) return;
        const total = parseInt(answer, 10);
        if (!total || total < 1) {
            showToast('Indicá una cantidad válida de personas.');
            return;
        }
        const { json } = await apiFetch(`/api/events/${activeEvent.id}/guests/merge`, {
            method: 'POST',
            body: JSON.stringify({ guest_ids: [holder.id, ...list.filter((g) => g.id !== holder.id).map((g) => g.id)], total }),
        });
        showToast(json?.message || 'No se pudieron unir las invitaciones.');
        onDone && onDone();
        loadGuests(activeEvent.id);
    };

    // Reminder review (all pending or one guest): the real message each one gets (approved template through the
    // official API, the bot's text through the bot) and an editor to change the text before sending
    const REMINDER_PLACEHOLDERS = [
        { key: 'nombre', label: 'Nombre' },
        { key: 'pareja', label: 'Anfitriones' },
        { key: 'fecha_limite', label: 'Fecha límite' },
        { key: 'lugar', label: 'Lugar' },
        { key: 'lugares', label: 'Lugares' },
        { key: 'link', label: 'Link invitación' },
    ];
    const openReminderReview = async (list, { title, description, confirmLabel, send }) => {
        if (!activeEvent || list.length === 0) return;
        const { ok, json } = await apiFetch(`/api/events/${activeEvent.id}/reminder-preview`, { method: 'POST', body: JSON.stringify({ guest_ids: list.map((g) => g.id) }) });
        if (!ok || !json) {
            showToast(json?.message || 'No se pudo preparar la vista previa del recordatorio.');
            return;
        }
        const info = Object.fromEntries((json.guests || []).map((x) => [x.id, x]));
        const channelTag = (x) => !x || x.channel !== 'cloud'
            ? { tag: 'Bot', tagClass: 'bg-zinc-100 text-zinc-600' }
            : { tag: x.in_window ? 'Oficial · texto' : 'Oficial · plantilla', tagClass: 'bg-emerald-100 text-emerald-700' };
        // Edited text for one guest, as it arrives: placeholders filled; official API outside the 24 h window
        // goes inside the "aviso" template (one paragraph, no buttons)
        const render = (item, text) => {
            const x = info[item.id];
            if (!x) return text;
            let source = text.trim();
            // Inside Meta's notice, which already says hello (same as the server: LocationNotice::withoutGreeting)
            if (json.external && x.channel === 'cloud' && !x.in_window) source = source.replace(/^\s*¡?\s*hola[^!\n]*!\s*(?:👋\s*)?/iu, '');
            let out = Object.entries(x.vars || {}).reduce((t, [k, v]) => t.split(`{${k}}`).join(v), source);
            if (json.signature && !/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/i.test(out)) out += `\n\n${json.signature}`;
            if (x.channel === 'cloud' && !x.in_window) {
                const oneLine = out.replace(/\s*[\r\n\t]+\s*/g, ' · ').replace(/ {2,}/g, ' ');
                out = json.notice_text
                    ? json.notice_text.split('{{nombre}}').join(x.first_name).split('{{mensaje}}').join(oneLine)
                    : oneLine;
            }
            return out;
        };
        const anyTemplate = (json.guests || []).some((x) => x.channel === 'cloud' && !x.in_window);
        setSendReview({
            title,
            description,
            confirmLabel,
            items: list.map((g) => ({
                id: g.id,
                name: g.name,
                phone: g.phone,
                detail: peopleText(Math.max(1, g.passes || 1)) + (g.reminder_count ? ` · ${g.reminder_count} recordatorio(s) enviados` : ''),
                ...channelTag(info[g.id]),
                preview: json.external && !info[g.id]?.buttons ? render(g, json.default_text) : (info[g.id]?.preview || reminderPreview(g)),
            })),
            editor: {
                defaultText: json.default_text || '',
                placeholders: json.external ? [...REMINDER_PLACEHOLDERS, { key: 'pedido', label: 'Opciones y datos' }] : REMINDER_PLACEHOLDERS,
                hint: json.external ? (anyTemplate ? 'Con el texto editado, a quienes tienen la etiqueta «Oficial · plantilla» les llega dentro del aviso aprobado por Meta: en un solo párrafo y sin botones.' : null) : anyTemplate
                    ? 'Con el texto editado, a quienes van por el WhatsApp oficial (etiqueta «Oficial · plantilla») les llega dentro del aviso aprobado por Meta: en un solo párrafo y sin los botones «Sí, voy» / «No voy a poder» (responden escribiendo). Sin editar, reciben el recordatorio con botones.'
                    : null,
                render,
            },
            onConfirm: async (ids, text) => {
                await send(ids, text);
                setSendReview(null);
                loadGuests(activeEvent.id);
            },
        });
    };

    const handleRemindAllPending = () => {
        if (!activeEvent) return;
        const list = guests.filter((g) => canRemind(activeEvent, g));
        const external = usesExternalInvitation(activeEvent);
        openReminderReview(list, {
            title: external ? `Recordar respuesta y datos (${list.length})` : `Recordar a pendientes (${list.length})`,
            description: external
                ? 'No respondieron o les falta mandar un dato. A cada uno se le pide lo que le falta y se le recuerda el link. Los que ya tuvieron un recordatorio en las últimas 12 h se saltean.'
                : 'Recibieron la invitación y todavía no respondieron. Cada recordatorio dice la cantidad de lugares actual. Salen de a uno, con pausas y respetando el cupo diario (los que ya tuvieron un recordatorio en las últimas 12 h se saltean).',
            confirmLabel: 'Enviar recordatorios',
            send: async (ids, text) => {
                const { json } = await apiFetch(`/api/events/${activeEvent.id}/send-bulk-queue`, { method: 'POST', body: JSON.stringify({ mode: 'reminder', guest_ids: ids, text }) });
                showToast(json?.message || 'No se pudieron programar los recordatorios.');
                setBulkTick((t) => t + 1);
            },
        });
    };

    // Sends the entry pass again by WhatsApp (e.g. after correcting how many people it is for)
    const handleResendQr = async (guest) => {
        const people = guest.confirmed_passes || guest.passes || 1;
        const partial = guest.confirmed_passes > 0 && guest.confirmed_passes !== guest.passes
            ? `\n(La invitación es para ${guest.passes}; confirmaron ${guest.confirmed_passes}. Si van todos, corregilo antes con ✏️ Editar → Confirmaron.)`
            : '';
        if (!window.confirm(`¿Reenviar el pase QR a ${guest.name} por WhatsApp?\n\nEl mensaje dirá que es válido para ${people} ${people === 1 ? 'persona' : 'personas'}.${partial}`)) return;
        const { json } = await apiFetch(`/api/guests/${guest.id}/resend-qr`, { method: 'POST' });
        showToast(json?.message || 'No se pudo reenviar el QR.');
    };

    const handleMarkSent = async (guestId) => {
        setGuests(prev => prev.map(g => g.id === guestId ? { ...g, whatsapp_status: 'sent' } : g));
        try {
            await apiFetch(`/api/guests/${guestId}/sent`, { method: 'POST' });
        } catch (err) {
            console.error(err);
        }
    };

    const handleDeleteGuest = (guestId) => {
        setConfirmModal({
            isOpen: true,
            title: 'Eliminar Invitado',
            message: '¿Estás seguro de eliminar este invitado de la lista?',
            confirmText: 'Sí, eliminar',
            variant: 'danger',
            onConfirm: async () => {
                setConfirmModal(prev => ({ ...prev, isOpen: false }));
                try {
                    const { ok } = await apiFetch(`/api/guests/${guestId}`, { method: 'DELETE' });
                    if (ok && activeEvent) {
                        loadGuests(activeEvent.id);
                        showToast('Invitado eliminado.');
                    }
                } catch (err) {
                    console.error(err);
                }
            }
        });
    };

    // Several at once, with a single confirmation. onDone gets the ones that could not be deleted
    const handleDeleteGuests = (list, note, onDone) => {
        const eventId = activeEvent?.id;
        if (!eventId || list.length === 0) return;
        const names = list.slice(0, 5).map((g) => g.name).join(', ') + (list.length > 5 ? ` y ${list.length - 5} más` : '');
        setConfirmModal({
            isOpen: true,
            title: list.length === 1 ? 'Eliminar Invitado' : `Eliminar ${list.length} Invitados`,
            message: `${names}.${note ? ` ${note}` : ''} Esta acción no se puede deshacer.`,
            confirmText: 'Sí, eliminar',
            variant: 'danger',
            onConfirm: async () => {
                const failed = [];
                for (const [i, guest] of list.entries()) {
                    setConfirmModal((prev) => ({ ...prev, loading: true, message: `Eliminando ${i + 1} de ${list.length}…` }));
                    try {
                        const { ok, status } = await apiFetch(`/api/guests/${guest.id}`, { method: 'DELETE' });
                        if (!ok && status !== 404) failed.push(guest.id); // 404: somebody else already deleted it
                    } catch (err) {
                        failed.push(guest.id);
                    }
                }
                setConfirmModal((prev) => ({ ...prev, isOpen: false, loading: false }));
                if (activeEventIdRef.current === eventId) {
                    onDone?.(failed);
                    loadGuests(eventId);
                }
                const deleted = list.length - failed.length;
                showToast(failed.length > 0
                    ? `Se eliminaron ${deleted} de ${list.length}. Los que faltan siguen seleccionados: probá de nuevo.`
                    : deleted === 1 ? 'Invitado eliminado.' : `${deleted} invitados eliminados.`);
            }
        });
    };

    // Screen suggested by the help chat (HelpAssistant::SCREENS): a tab, or a window opened from the menu
    const handleHelpGo = (id) => {
        if (id === 'create_event') {
            setEditingEvent(null);
            setIsCreateEventModalOpen(true);
        } else if (id === 'event_settings' || id === 'plan_request') {
            if (!activeEvent) return showToast('Primero elegí un evento.');
            (id === 'event_settings' ? setIsSettingsModalOpen : setIsChatbotUpgradeOpen)(true);
        } else {
            setActiveTab(id);
        }
    };

    const handleClearAll = () => {
        if (!activeEvent) return;
        setConfirmModal({
            isOpen: true,
            title: 'Borrar Toda la Lista',
            message: '¿ATENCIÓN: Querés borrar TODOS los invitados de la lista? Esta acción no se puede deshacer.',
            confirmText: 'Sí, vaciar lista',
            variant: 'danger',
            onConfirm: async () => {
                setConfirmModal(prev => ({ ...prev, isOpen: false }));
                try {
                    const { ok } = await apiFetch(`/api/events/${activeEvent.id}/guests/clear`, { method: 'DELETE' });
                    if (ok) {
                        loadGuests(activeEvent.id);
                        showToast('Lista de invitados vaciada.');
                    }
                } catch (err) {
                    console.error(err);
                }
            }
        });
    };

    if (loading && !events) {
        return (
            <div className="min-h-screen bg-rose-50/40 dark:bg-zinc-950 flex items-center justify-center p-4">
                <div className="flex flex-col items-center gap-3">
                    <Heart className="w-10 h-10 text-rose-500 animate-pulse" />
                    <span className="text-sm font-semibold text-zinc-600 dark:text-zinc-400">Cargando Wedding Planner...</span>
                </div>
            </div>
        );
    }

    return (
        <div className="min-h-screen w-full bg-[#FAF7F4] dark:bg-[#0B0809] text-stone-900 dark:text-stone-100 font-sans antialiased flex transition-colors duration-200">
            {/* Sidebar Navigation */}
            <Sidebar
                user={user}
                events={events}
                activeEvent={activeEvent}
                onSelectEvent={handleSelectEvent}
                activeTab={activeTab}
                setActiveTab={setActiveTab}
                onOpenCreateEvent={() => setIsCreateEventModalOpen(true)}
                onOpenSettings={user?.role === 'admin' ? () => setIsSettingsModalOpen(true) : null}
                onOpenUpgradeBot={() => setIsChatbotUpgradeOpen(true)}
                onLogout={onLogout}
                theme={theme}
                onToggleTheme={handleToggleTheme}
                pendingRequestsCount={pendingRequestsCount}
                pendingContracts={{
                    event: pendingContracts.items.filter(i => i.type === 'event').length,
                    casita: pendingContracts.items.filter(i => i.type === 'casita').length,
                }}
                hasAppUpdate={appUpdate.has_update}
                unreadMessages={unreadMessages}
            />

            {/* Main Area */}
            <div className="flex-1 flex flex-col min-w-0">
                {/* Navbar */}
                <Navbar
                    event={activeEvent}
                    user={user}
                    onOpenSettings={user?.role === 'admin' ? () => setIsSettingsModalOpen(true) : null}
                    onRefresh={() => activeEvent && loadGuests(activeEvent.id)}
                    onLogout={onLogout}
                    theme={theme}
                    onToggleTheme={handleToggleTheme}
                    onOpenUpgradeBot={() => setIsChatbotUpgradeOpen(true)}
                />

                {/* Main Content */}
                <main className="p-4 sm:p-8 space-y-8 flex-1">
                    {/* Background sends in the other screens (the panel and the guest list have them above the list) */}
                    {activeSends.length > 0 && !showsSends && !sendsHidden && !isWhatsAppModalOpen && (
                        <div className="fixed bottom-6 left-6 z-40 w-80 max-w-[calc(100vw-3rem)] p-4 rounded-2xl bg-white dark:bg-zinc-900 border border-emerald-200 dark:border-emerald-900 shadow-2xl text-left">
                            <button
                                type="button"
                                onClick={() => setSendsHidden(true)}
                                className="absolute top-2 right-2 p-1 rounded-lg text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition-colors"
                                title="Ocultar (el envío sigue)"
                                aria-label="Ocultar (el envío sigue)"
                            >
                                <X className="w-3.5 h-3.5" />
                            </button>
                            <button type="button" onClick={() => setActiveTab('guests')} className="block w-full text-left space-y-3 cursor-pointer" title="Ver en la lista de invitados">
                                {activeSends.map((send) => (
                                    <span key={send.mode} className="block space-y-1.5">
                                        <span className="flex items-center justify-between gap-2 pr-6 text-xs font-black text-zinc-900 dark:text-white">
                                            {sendLabel(send)} <span className="text-emerald-600">{send.percent}%</span>
                                        </span>
                                        <SendBar send={send} />
                                        <span className="block text-[11px] text-zinc-500">{sendDetail(send)}</span>
                                    </span>
                                ))}
                            </button>
                        </div>
                    )}

                    {/* Toast Notification */}
                    {toastMessage && (
                        <div className="fixed bottom-6 right-6 z-50 bg-zinc-900 text-white dark:bg-white dark:text-zinc-900 px-5 py-3 rounded-2xl shadow-2xl font-bold text-xs flex items-center gap-2 animate-bounce">
                            <Sparkles className="w-4 h-4 text-amber-400 dark:text-amber-500" />
                            <span>{toastMessage}</span>
                        </div>
                    )}

                    {/* New app version notice */}
                    {appUpdate.has_update && appUpdate.latest && activeTab !== 'app' && (
                        <div className="p-4 rounded-2xl bg-gradient-to-r from-rose-500 to-amber-500 text-white flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-lg">
                            <div className="flex items-center gap-3">
                                <div className="p-2 rounded-xl bg-white/20"><Sparkles className="w-5 h-5" /></div>
                                <div>
                                    <div className="text-sm font-black">Nueva versión de la app: {appUpdate.latest.version}</div>
                                    <div className="text-xs text-white/85">Descargala e instalala en tu celular para tener las últimas mejoras.</div>
                                </div>
                            </div>
                            <div className="flex items-center gap-2 shrink-0">
                                <button onClick={() => setActiveTab('app')} className="px-4 py-2 rounded-xl bg-white text-rose-600 text-xs font-black hover:bg-rose-50">
                                    Ver y descargar
                                </button>
                                <button onClick={dismissAppUpdate} className="px-3 py-2 rounded-xl text-xs font-bold text-white/90 hover:bg-white/15">
                                    Cerrar
                                </button>
                            </div>
                        </div>
                    )}

                    {/* Read-only notice for finished / inactive events */}
                    {activeEvent && !isEventActive && isEventView && (
                        <div className="p-4 rounded-2xl bg-amber-50 dark:bg-amber-950/40 border border-amber-200 dark:border-amber-900/60 text-amber-900 dark:text-amber-200 text-xs flex items-center gap-3 shadow-sm">
                            <span className="text-base shrink-0">🔒</span>
                            <div>
                                <div className="font-black">Evento finalizado o inactivo (modo solo lectura)</div>
                                <div className="opacity-90">
                                    Podés consultar el historial y exportar reportes, pero los envíos de WhatsApp, la carga de invitados y las modificaciones están deshabilitados.
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Active View based on activeTab */}
                    {activeTab === 'app' ? (
                        <AppReleases user={user} showToast={showToast} onReleasesChanged={loadAppUpdate} />
                    ) : activeTab === 'ai-list' && !isHostess ? (
                        <AiListAssistant event={activeEvent} showToast={showToast} onImported={() => { setActiveTab('guests'); activeEvent && loadGuests(activeEvent.id); }} />
                    ) : activeTab === 'whatsapp' && !isHostess ? (
                        <WhatsAppWeb event={activeEvent} guests={guests} user={user} showToast={showToast} refreshKey={messagesVersion} />
                    ) : activeTab === 'messages' && !isHostess ? (
                        <MessagesInbox event={activeEvent} user={user} showToast={showToast} onUnreadChange={setUnreadMessages} refreshKey={messagesVersion} />
                    ) : activeTab === 'hostesses' && (user?.role === 'admin' || user?.role === 'planner') ? (
                        <HostessesManagement user={user} events={events} showToast={showToast} />
                    ) : activeTab === 'planners' && user?.role === 'admin' ? (
                        <PlannersManagement
                            onOpenCreateEvent={(plannerId) => {
                                setPreselectedPlannerId(plannerId);
                                setIsCreateEventModalOpen(true);
                            }}
                            onRequestsCountChange={setPendingRequestsCount}
                        />
                    ) : activeTab === 'events_admin' && user?.role === 'admin' ? (
                        <EventsManagement
                            onOpenCreateEvent={() => { setEditingEvent(null); setIsCreateEventModalOpen(true); }}
                            onEditEvent={(ev) => { setEditingEvent(ev); setIsCreateEventModalOpen(true); }}
                            onDeleteEvent={() => loadEvents()}
                            onSelectEvent={(ev) => {
                                handleSelectEvent(ev);
                                setActiveTab('dashboard');
                            }}
                        />
                    ) : activeTab.startsWith('casita_') && user?.role === 'admin' ? (
                        <CasitaModule view={activeTab} setView={setActiveTab} showToast={showToast} />
                    ) : activeTab === 'event_types' && user?.role === 'admin' ? (
                        <EventTypesManagement
                            showToast={showToast}
                        />
                    ) : activeTab === 'bracelets' ? (
                        <BraceletsPanel
                            event={activeEvent}
                            user={user}
                            guests={guests}
                            showToast={showToast}
                            onGuestsChanged={() => activeEvent && loadGuests(activeEvent.id)}
                        />
                    ) : activeTab === 'tables' ? (
                        <TableDistribution
                            eventId={activeEvent?.id}
                            eventTitle={activeEvent?.couple_names || activeEvent?.title}
                            event={activeEvent}
                            user={user}
                            showToast={showToast}
                            onOpenCreateEvent={user?.role === 'admin' ? () => { setEditingEvent(null); setIsCreateEventModalOpen(true); } : null}
                        />
                    ) : activeTab === 'timing' ? (
                        <EventTiming
                            eventId={activeEvent?.id}
                            event={activeEvent}
                            showToast={showToast}
                            user={user}
                        />
                    ) : activeTab === 'invitation' ? (
                        <EventInteractivePanel
                            event={activeEvent}
                            user={user}
                            guests={guests}
                            onUpdateEvent={handleSelectEvent}
                            onOpenWhatsAppModal={!isHostess && activeEvent?.is_active !== false ? () => setIsWhatsAppModalOpen(true) : null}
                            showToast={showToast}
                        />
                    ) : activeTab === 'guests' ? (
                        !activeEvent ? (
                            <div className="p-12 text-center bg-[#FFFDFB] dark:bg-[#141012] rounded-3xl border border-stone-200/80 dark:border-zinc-800 shadow-sm space-y-5 max-w-lg mx-auto my-12 animate-fade-in font-sans">
                                <div className="w-16 h-16 rounded-2xl bg-gradient-to-br from-rose-50 to-amber-50 dark:from-rose-950/50 dark:to-amber-950/40 text-rose-600 dark:text-rose-400 flex items-center justify-center mx-auto border border-rose-200/60 dark:border-rose-900/40 shadow-sm">
                                    <Users className="w-7 h-7" />
                                </div>
                                <div className="space-y-1.5">
                                    <h3 className="font-serif-luxury text-2xl font-semibold text-stone-900 dark:text-stone-100">
                                        Sin evento seleccionado
                                    </h3>
                                    <p className="text-xs text-stone-500 dark:text-zinc-400 max-w-sm mx-auto leading-relaxed">
                                        Para gestionar invitados, importar listas y enviar confirmaciones por WhatsApp, primero debés seleccionar un evento asignado.
                                    </p>
                                </div>
                                {user?.role === 'admin' ? (
                                    <button
                                        type="button"
                                        onClick={() => { setEditingEvent(null); setIsCreateEventModalOpen(true); }}
                                        className="px-6 py-3 rounded-xl bg-gradient-to-r from-[#2B1820] via-[#4A2230] to-rose-700 hover:brightness-110 text-amber-100 text-xs font-bold shadow-md active:scale-[0.98] transition-all inline-flex items-center gap-2 cursor-pointer"
                                    >
                                        <Plus className="w-4 h-4 text-amber-300" />
                                        <span>Crear Primer Evento</span>
                                    </button>
                                ) : (
                                    <div className="p-4 bg-stone-50 dark:bg-zinc-900/70 rounded-2xl text-xs text-stone-500 dark:text-zinc-400 font-medium max-w-sm mx-auto border border-stone-200/70 dark:border-zinc-800">
                                        Actualmente no tenés ningún evento activo asignado. El Administrador dará de alta y te asignará tus eventos correspondientes según tu plan.
                                    </div>
                                )}
                            </div>
                        ) : (() => {
                            const totalPeople = guests.reduce((sum, g) => sum + Math.max(1, (g.adults || 0) + (g.youth || 0) + (g.children || 0)), 0);
                            const confirmedInv = guests.filter(g => ['confirmed', 'attended'].includes(g.status)).length;
                            const pendingInv = guests.filter(g => g.status === 'pending').length;
                            const declinedInv = guests.filter(g => g.status === 'declined').length;
                            const sentInv = guests.filter(g => g.whatsapp_status === 'sent').length;
                            const assignedTables = guests.filter(g => Boolean(g.table_number)).length;
                            const dateMatch = /^(\d{4})-(\d{2})-(\d{2})/.exec(activeEvent?.event_date || '');
                            const months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
                            const formattedDate = dateMatch ? `${parseInt(dateMatch[3], 10)} ${months[parseInt(dateMatch[2], 10) - 1] || dateMatch[2]} ${dateMatch[1]}` : null;

                            return (
                            <div className="space-y-6 animate-fade-in">
                                {/* Editorial Hero Banner for Lista de Invitados */}
                                <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                                    <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                                    <div className="pointer-events-none absolute -bottom-24 right-10 w-72 h-72 rounded-full bg-amber-400/10 blur-3xl" />
                                    <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                                    <div className="relative z-10 p-6 sm:p-8 flex flex-col lg:flex-row lg:items-center justify-between gap-6">
                                        <div className="space-y-2.5 min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                                                    <Users className="w-3 h-3" /> Lista de Invitados
                                                </span>
                                                {(isHostess || !isEventActive) && (
                                                    <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-white/10 border border-white/15 text-stone-300 text-[10px] font-semibold">
                                                        Solo lectura
                                                    </span>
                                                )}
                                            </div>

                                            <h2 className="font-serif-luxury text-3xl sm:text-4xl font-semibold tracking-tight text-white leading-tight truncate">
                                                {activeEvent?.couple_names || activeEvent?.title}
                                            </h2>

                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-stone-300/85">
                                                {formattedDate && (
                                                    <span className="inline-flex items-center gap-1.5">
                                                        <Calendar className="w-3.5 h-3.5 text-amber-300/80" />
                                                        <span>{formattedDate}</span>
                                                    </span>
                                                )}
                                                {activeEvent?.location && (
                                                    <span className="inline-flex items-center gap-1.5 truncate max-w-sm">
                                                        <MapPin className="w-3.5 h-3.5 text-rose-300/80 shrink-0" />
                                                        <span className="truncate">{activeEvent.location}</span>
                                                    </span>
                                                )}
                                            </div>
                                        </div>

                                        {/* Compact Editorial Count Pill */}
                                        <div className="flex items-center gap-5 bg-white/[0.06] backdrop-blur-sm px-5 py-3 rounded-2xl border border-amber-200/15 self-start lg:self-auto shrink-0">
                                            <div className="text-right">
                                                <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-white leading-none">
                                                    {guests.length}
                                                </div>
                                                <div className="text-[11px] text-stone-300/80 font-medium mt-1">
                                                    {guests.length === 1 ? 'Invitación' : 'Invitaciones'}
                                                </div>
                                            </div>
                                            <div className="h-9 w-px bg-white/15" />
                                            <div>
                                                <div className="font-serif-luxury text-2xl sm:text-3xl font-semibold text-amber-200 leading-none">
                                                    {totalPeople}
                                                </div>
                                                <div className="text-[11px] text-stone-300/80 font-medium mt-1">
                                                    {totalPeople === 1 ? 'Persona' : 'Personas'}
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Live Summary Strip */}
                                    <div className="relative z-10 border-t border-white/10 bg-black/20 px-6 sm:px-8 py-3 grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                                        <div className="flex items-center gap-2">
                                            <span className="w-2 h-2 rounded-full bg-emerald-400 shrink-0" />
                                            <span className="text-stone-400">Confirmados:</span>
                                            <strong className="text-white font-semibold">{confirmedInv}</strong>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="w-2 h-2 rounded-full bg-amber-300 shrink-0" />
                                            <span className="text-stone-400">Pendientes:</span>
                                            <strong className="text-white font-semibold">{pendingInv}</strong>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="w-2 h-2 rounded-full bg-rose-400 shrink-0" />
                                            <span className="text-stone-400">Rechazados:</span>
                                            <strong className="text-white font-semibold">{declinedInv}</strong>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="w-2 h-2 rounded-full bg-violet-400 shrink-0" />
                                            <span className="text-stone-400">Enviados WA:</span>
                                            <strong className="text-white font-semibold">{sentInv}</strong>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="w-2 h-2 rounded-full bg-sky-400 shrink-0" />
                                            <span className="text-stone-400">Con mesa:</span>
                                            <strong className="text-white font-semibold">{assignedTables}</strong>
                                        </div>
                                    </div>
                                </div>

                                <SendProgress sends={sends} onStop={stopSends} />

                                <GuestList
                                    guests={guests}
                                    readOnly={isHostess || !isEventActive}
                                    eventTitle={activeEvent?.couple_names || activeEvent?.title}
                                    onOpenAddModal={() => { setEditingGuest(null); setIsAddModalOpen(true); }}
                                    onOpenExcelModal={() => setActiveTab('ai-list')}
                                    onOpenWhatsAppModal={() => setIsWhatsAppModalOpen(true)}
                                    onEditGuest={(guest) => { setEditingGuest(guest); setIsAddModalOpen(true); }}
                                    onUpdateGuest={handleUpdateGuest}
                                    onDeleteGuest={handleDeleteGuest}
                                    onDeleteGuests={handleDeleteGuests}
                                    onClearAll={handleClearAll}
                                    onMarkSent={handleMarkSent}
                                    onResendQr={handleResendQr}
                                    onSendReminder={handleSendReminder}
                                    onRemindAllPending={handleRemindAllPending}
                                    onSendCorrections={handleSendCorrections}
                                    onSendCountCorrection={handleSendCountCorrection}
                                    onCorrectLocation={() => setIsLocationModalOpen(true)}
                                    event={activeEvent}
                                    onMergeGuests={handleMergeGuests}
                                />
                            </div>
                            );
                        })()
                    ) : (
                        <>
                            {/* Role Banner / Admin Notification */}
                            {user?.role === 'admin' && (
                                <div className="p-4 sm:px-5 rounded-2xl bg-gradient-to-r from-[#FFFBF4] via-amber-50/60 to-rose-50/40 dark:from-[#1A1412] dark:via-[#171213] dark:to-[#1A1215] border border-amber-200/70 dark:border-amber-900/40 text-amber-950 dark:text-amber-200/90 text-xs font-medium flex items-center justify-between flex-wrap gap-3 shadow-xs">
                                    <div className="flex items-center gap-2.5">
                                        <div className="w-8 h-8 rounded-xl bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/20 flex items-center justify-center shrink-0">
                                            <ShieldCheck className="w-4 h-4" />
                                        </div>
                                        <span>Estás navegando como <strong className="font-bold">Administrador</strong>. Podés crear eventos y asignárselos a tus Wedding Planners.</span>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setActiveTab('planners')}
                                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white dark:bg-zinc-900 text-stone-800 dark:text-amber-200 border border-amber-200/80 dark:border-amber-800/50 hover:bg-amber-50 dark:hover:bg-zinc-800 font-semibold transition-all text-xs cursor-pointer"
                                        >
                                            <UserCheck className="w-3.5 h-3.5 text-amber-600 dark:text-amber-400" />
                                            <span>Planners & Planes</span>
                                            {pendingRequestsCount > 0 && (
                                                <span className="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white animate-pulse">
                                                    {pendingRequestsCount}
                                                </span>
                                            )}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => { setEditingEvent(null); setIsCreateEventModalOpen(true); }}
                                            className="flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#2B1820] hover:bg-[#3C222D] text-amber-100 font-semibold transition-all text-xs shadow-sm cursor-pointer"
                                        >
                                            <Plus className="w-3.5 h-3.5 text-amber-300" />
                                            <span>Crear Evento</span>
                                        </button>
                                    </div>
                                </div>
                            )}

                            {!activeEvent ? (
                                <div className="p-12 text-center bg-[#FFFDFB] dark:bg-[#141012] rounded-3xl border border-stone-200/80 dark:border-zinc-800 shadow-sm space-y-5 max-w-lg mx-auto my-12 animate-fade-in font-sans">
                                    <div className="w-16 h-16 rounded-2xl bg-gradient-to-br from-rose-50 to-amber-50 dark:from-rose-950/50 dark:to-amber-950/40 text-rose-600 dark:text-rose-400 flex items-center justify-center mx-auto border border-rose-200/60 dark:border-rose-900/40 shadow-sm">
                                        <Heart className="w-7 h-7 fill-rose-500/20" />
                                    </div>
                                    <div className="space-y-1.5">
                                        <h3 className="font-serif-luxury text-2xl font-semibold text-stone-900 dark:text-stone-100">
                                            ¡Bienvenido al Panel de Confirmaciones!
                                        </h3>
                                        <p className="text-xs text-stone-500 dark:text-zinc-400 max-w-sm mx-auto leading-relaxed">
                                            {user?.role === 'admin'
                                                ? 'Actualmente no hay ningún evento registrado en la plataforma. Creá un evento para comenzar a gestionar invitados y confirmaciones.'
                                                : 'Actualmente no tenés ningún evento activo asignado a tu cuenta.'}
                                        </p>
                                    </div>
                                    {user?.role === 'admin' ? (
                                        <button
                                            type="button"
                                            onClick={() => { setEditingEvent(null); setIsCreateEventModalOpen(true); }}
                                            className="px-6 py-3 rounded-xl bg-gradient-to-r from-[#2B1820] via-[#4A2230] to-rose-700 hover:brightness-110 text-amber-100 text-xs font-bold shadow-md active:scale-[0.98] transition-all inline-flex items-center gap-2 cursor-pointer"
                                        >
                                            <Plus className="w-4 h-4 text-amber-300" />
                                            <span>Crear Mi Primer Evento</span>
                                        </button>
                                    ) : (
                                        <div className="p-4 bg-rose-50/60 dark:bg-rose-950/30 rounded-2xl text-xs text-rose-800 dark:text-rose-300 font-medium max-w-md mx-auto border border-rose-200/70 dark:border-rose-900/40">
                                            Tu usuario Planner está activo. El Administrador creará y te habilitará los eventos correspondientes a tu plan.
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <>
                                    {/* Hero Banner for Empty State */}
                                    {guests.length === 0 && isEventActive && (
                                        <div className="relative p-7 sm:p-8 rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl flex flex-col md:flex-row items-start md:items-center justify-between gap-6 overflow-hidden">
                                            <div className="pointer-events-none absolute -top-20 -left-16 w-64 h-64 rounded-full bg-rose-500/15 blur-3xl" />
                                            <div className="pointer-events-none absolute -bottom-24 right-10 w-64 h-64 rounded-full bg-amber-400/10 blur-3xl" />
                                            <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                                            <div className="space-y-2 max-w-xl relative z-10">
                                                <span className="inline-flex items-center gap-1.5 text-[10px] font-semibold tracking-[0.18em] uppercase px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200">
                                                    <Sparkles className="w-3 h-3" />
                                                    {activeEvent.couple_names || activeEvent.title}
                                                </span>
                                                <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight">
                                                    ¡Comenzá a armar la lista de invitados!
                                                </h2>
                                                <p className="text-xs sm:text-sm text-stone-300/85 leading-relaxed">
                                                    Subí tu archivo Excel con los nombres y teléfonos para revisar los datos y automatizar los mensajes de WhatsApp y la confirmación de asistencia.
                                                </p>
                                            </div>

                                            <div className="flex flex-wrap items-center gap-3 shrink-0 relative z-10">
                                                <button
                                                    type="button"
                                                    onClick={() => setActiveTab('ai-list')}
                                                    className="flex items-center gap-2 px-5 py-3 rounded-xl bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 text-[#1B1015] font-bold text-xs shadow-lg shadow-black/30 transition-all active:scale-[0.98] cursor-pointer"
                                                >
                                                    <FileSpreadsheet className="w-4 h-4" />
                                                    <span>Subir Archivo Excel</span>
                                                </button>
                                            </div>
                                        </div>
                                    )}

                                    {/* Metrics Cards */}
                                    <StatsCards stats={stats} event={activeEvent} />

                                    <SendProgress sends={sends} onStop={stopSends} />

                                    {/* Guest List Component */}
                                    <GuestList
                                        guests={guests}
                                        readOnly={isHostess || !isEventActive}
                                        eventTitle={activeEvent?.couple_names || activeEvent?.title}
                                        onOpenAddModal={() => { setEditingGuest(null); setIsAddModalOpen(true); }}
                                        onOpenExcelModal={() => setActiveTab('ai-list')}
                                        onOpenWhatsAppModal={() => setIsWhatsAppModalOpen(true)}
                                        onEditGuest={(guest) => { setEditingGuest(guest); setIsAddModalOpen(true); }}
                                        onUpdateGuest={handleUpdateGuest}
                                        onDeleteGuest={handleDeleteGuest}
                                    onDeleteGuests={handleDeleteGuests}
                                        onClearAll={handleClearAll}
                                        onMarkSent={handleMarkSent}
                                        onResendQr={handleResendQr}
                                        onSendReminder={handleSendReminder}
                                        onRemindAllPending={handleRemindAllPending}
                                        onSendCorrections={handleSendCorrections}
                                        onSendCountCorrection={handleSendCountCorrection}
                                        onCorrectLocation={() => setIsLocationModalOpen(true)}
                                        event={activeEvent}
                                        onMergeGuests={handleMergeGuests}
                                    />
                                </>
                            )}
                        </>
                    )}
                </main>
            </div>

            <HelpAssistant role={user?.role} screen={activeTab} eventId={activeEvent?.id} onGo={handleHelpGo} />

            {/* Modals */}
            <ExcelUploadModal
                isOpen={isExcelModalOpen}
                onClose={() => setIsExcelModalOpen(false)}
                event={activeEvent}
                currentGuestsCount={guests.length}
                onImportSuccess={(msg) => { showToast(msg); activeEvent && loadGuests(activeEvent.id); }}
                allowAutoSend={botOn}
                onOpenUpgradeBot={() => { setIsExcelModalOpen(false); setIsChatbotUpgradeOpen(true); }}
            />

            <AddGuestModal
                isOpen={isAddModalOpen}
                onClose={() => { setIsAddModalOpen(false); setEditingGuest(null); }}
                eventId={activeEvent?.id}
                guestToEdit={editingGuest}
                onGuestAdded={(guest) => { showToast(`Invitado ${guest.name} agregado`); activeEvent && loadGuests(activeEvent.id); }}
                onGuestUpdated={(guest) => { showToast(`Invitado ${guest.name} actualizado`); activeEvent && loadGuests(activeEvent.id); }}
            />

            {user?.role === 'admin' && activeEvent && (
                <EventSettingsModal
                    isOpen={isSettingsModalOpen}
                    onClose={() => setIsSettingsModalOpen(false)}
                    event={activeEvent}
                    user={user}
                    onSave={handleSaveEvent}
                />
            )}

            <WhatsAppBulkModal
                isOpen={isWhatsAppModalOpen}
                onClose={() => setIsWhatsAppModalOpen(false)}
                event={activeEvent}
                guests={guests}
                onMarkSent={handleMarkSent}
                bulkProgress={sends.find((s) => s.mode === 'invitation')}
                onBulkChanged={() => setBulkTick((t) => t + 1)}
            />

            {user?.role === 'admin' && (
                <CreateEventModal
                    isOpen={isCreateEventModalOpen}
                    eventToEdit={editingEvent}
                    onClose={() => { setIsCreateEventModalOpen(false); setEditingEvent(null); }}
                    onEventCreated={(newEvent) => {
                        showToast(editingEvent ? `Evento "${newEvent.title}" actualizado` : `Evento "${newEvent.title}" creado`);
                        loadEvents(newEvent.id);
                    }}
                />
            )}

            {activeEvent && !isHostess && (
                <LocationNoticeModal
                    open={isLocationModalOpen}
                    event={activeEvent}
                    canEdit={user?.role === 'admin'}
                    onClose={() => setIsLocationModalOpen(false)}
                    onEventUpdated={(updated) => {
                        setActiveEvent((prev) => (prev?.id === updated.id ? { ...prev, ...updated } : prev));
                        setEvents((prev) => prev.map((e) => (e.id === updated.id ? { ...e, ...updated } : e)));
                    }}
                    onReview={setSendReview}
                    onQueued={() => setBulkTick((t) => t + 1)}
                    showToast={showToast}
                />
            )}

            <SendReviewModal
                open={Boolean(sendReview)}
                title={sendReview?.title}
                description={sendReview?.description}
                items={sendReview?.items || []}
                confirmLabel={sendReview?.confirmLabel || 'Enviar'}
                editor={sendReview?.editor || null}
                onConfirm={(ids, text) => sendReview?.onConfirm(ids, text)}
                onClose={() => setSendReview(null)}
            />

            <ConfirmModal
                isOpen={confirmModal.isOpen}
                onClose={() => setConfirmModal(prev => ({ ...prev, isOpen: false }))}
                onConfirm={confirmModal.onConfirm}
                title={confirmModal.title}
                message={confirmModal.message}
                confirmText={confirmModal.confirmText}
                variant={confirmModal.variant}
                loading={Boolean(confirmModal.loading)}
            />

            <PlanUpgradeChatbotModal
                isOpen={isChatbotUpgradeOpen}
                onClose={() => setIsChatbotUpgradeOpen(false)}
                event={activeEvent}
                currentGuestsCount={guests.length}
                user={user}
                onRequestSent={() => {
                    showToast('¡Solicitud de plan enviada con éxito!');
                    if (activeEvent) loadEvents(activeEvent.id);
                }}
            />
        </div>
    );
}

// Main App Router with Authentication State
function App() {
    const [user, setUser] = useState(null);
    const [authChecked, setAuthChecked] = useState(false);

    const path = window.location.pathname;
    const rsvpMatch = path.match(/^\/confirmar\/(.+)$/);
    const projectionMatch = path.match(/^\/evento\/([A-Za-z0-9]+)\/proyeccion\/?$/);
    const publicDedicationMatch = path.match(/^\/evento\/([A-Za-z0-9]+)\/dedicatoria\/?$/);
    const publicInvitationMatch = path.match(/^\/evento\/([A-Za-z0-9]+)\/invitacion\/?$/);
    const liveBroadcastMatch = path.match(/^\/evento\/([A-Za-z0-9]+)\/en-vivo\/?$/);
    const demoInvitationMatch = path === '/demo/invitacion' || path === '/demo/invitacion/';

    const isPublicRoute = rsvpMatch || projectionMatch || publicDedicationMatch || publicInvitationMatch || liveBroadcastMatch || demoInvitationMatch;

    useEffect(() => {
        if (!isPublicRoute) {
            checkAuth();
        } else {
            setAuthChecked(true);
        }
    }, []);

    const checkAuth = async () => {
        try {
            const { ok, json } = await apiFetch('/api/auth/user');
            if (ok && json?.authenticated) {
                setUser(json.user);
            } else {
                setUser(null);
            }
        } catch (err) {
            console.error(err);
            setUser(null);
        } finally {
            setAuthChecked(true);
        }
    };

    const handleLogout = async () => {
        try {
            await apiFetch('/api/auth/logout', { method: 'POST' });
            setUser(null);
        } catch (err) {
            console.error(err);
        }
    };

    // Public routes that bypass login:
    if (rsvpMatch && rsvpMatch[1]) {
        return <GuestRsvp token={rsvpMatch[1]} />;
    }

    if (demoInvitationMatch) {
        return <GuestRsvp demo={buildDemoInvitation(new URLSearchParams(window.location.search))} />;
    }

    if (publicInvitationMatch && publicInvitationMatch[1]) {
        return <GuestRsvp eventId={publicInvitationMatch[1]} isPublic={true} />;
    }

    if (projectionMatch && projectionMatch[1]) {
        return <LiveProjectionScreen eventId={projectionMatch[1]} />;
    }

    if (publicDedicationMatch && publicDedicationMatch[1]) {
        return <PublicDedicationPage eventId={publicDedicationMatch[1]} />;
    }

    if (liveBroadcastMatch && liveBroadcastMatch[1]) {
        return <LiveBroadcastCamera eventId={liveBroadcastMatch[1]} />;
    }

    if (!authChecked) {
        return (
            <div className="min-h-screen bg-rose-50/40 dark:bg-zinc-950 flex items-center justify-center p-4">
                <div className="flex flex-col items-center gap-3">
                    <Heart className="w-10 h-10 text-rose-500 animate-pulse" />
                    <span className="text-sm font-semibold text-zinc-600 dark:text-zinc-400">Verificando sesión...</span>
                </div>
            </div>
        );
    }

    // Render Login screen if not logged in
    if (!user) {
        return <Login onLoginSuccess={(u) => setUser(u)} />;
    }

    // Render Dashboard if logged in
    return <Dashboard user={user} onLogout={handleLogout} />;
}

// Mount React App
const rootElement = document.getElementById('app');
if (rootElement) {
    const root = createRoot(rootElement);
    root.render(
        <React.StrictMode>
            <App />
        </React.StrictMode>
    );
}
