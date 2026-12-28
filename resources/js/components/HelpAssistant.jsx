import React, { useEffect, useRef, useState } from 'react';
import { ArrowRight, Check, ListChecks, MessageSquarePlus, Send, X } from 'lucide-react';
import { apiFetch } from '../api';
import WeddingBot, { BOT_NAME } from './WeddingBot';

// First questions offered, by screen (the rest use the general ones)
const SUGGESTIONS = {
    guests: ['¿Cuántos confirmaron?', '¿A cuántos no les envié la invitación?', '¿Cómo envío un recordatorio?', '¿Cómo cambio la cantidad de personas de un invitado?'],
    messages: ['¿Cuántos esperan respuesta?', '¿Qué responde el bot solo?', '¿Qué significa «Responder»?', '¿Qué hace el botón «Resuelto»?'],
    whatsapp: ['¿En qué se diferencia de Mensajes?', '¿Puedo editar un mensaje enviado?'],
    'ai-list': ['¿Cómo subo mi Excel?', '¿Por qué hay filas en rojo?', '¿Al importar se envían las invitaciones?'],
    tables: ['¿Cuántas personas están sin mesa?', '¿Cómo asigno las mesas desde Excel?', '¿Cómo imprimo la lista para la entrada?'],
    timing: ['¿Cómo cargo el cronograma desde un Word?'],
    invitation: ['¿Cómo confirma el invitado desde la web?', '¿Cómo muestro las dedicatorias en la pantalla?'],
    bracelets: ['¿Cómo entrego una pulsera en la puerta?', '¿Qué hago si se pierde una pulsera?'],
    hostesses: ['¿Cómo le doy acceso a una anfitriona?', '¿Qué puede ver una anfitriona?'],
    app: ['¿Cómo instalo la app?', '¿Funciona sin internet?'],
    planners: ['¿Cómo apruebo un cambio de plan?', '¿Cómo creo una wedding planner?'],
    events_admin: ['¿Qué pasa si deshabilito un evento?', '¿Cómo subo el contrato firmado?'],
    casita_dashboard: ['¿Cuánto se facturó este mes?', '¿Quiénes tienen saldo sin cobrar?', '¿Qué eventos hay próximos?'],
    casita_payments: ['¿Cuánto entró este mes?', '¿Cómo registro un pago?'],
    casita_events: ['¿Qué eventos hay este mes?', '¿Cómo armo un presupuesto?', '¿Cómo descargo el PDF?'],
    casita_losses: ['¿Cómo hago la liquidación después del evento?'],
};
const GENERAL = {
    hostess: ['¿Cuántos ya ingresaron?', '¿Cómo registro un ingreso?', '¿Qué hago si el invitado no tiene su QR?', '¿Cómo instalo la app?'],
    planner: ['¿Cuántos confirmaron?', '¿Cuándo vence el plazo para confirmar?', '¿Cómo envío las invitaciones?', '¿Qué hace el bot de WhatsApp?'],
    admin: ['¿Cuántos confirmaron?', '¿Qué contratos faltan firmar?', '¿Cómo creo un evento?', '¿Cómo envío las invitaciones?'],
};
const ROLE_LABEL = { admin: 'Administrador', planner: 'Planner', hostess: 'Anfitriona' };

// **bold** and line breaks, as text (never as HTML)
const Rich = ({ text }) => text.split('\n').map((line, i) => (
    <span key={i} className={`block ${line.trim() ? '' : 'h-2'}`}>
        {line.split(/(\*\*[^*]+\*\*)/).map((part, j) => (part.startsWith('**') && part.endsWith('**') && part.length > 4
            ? <strong key={j} className="font-bold">{part.slice(2, -2)}</strong>
            : part))}
    </span>
));

/** What the assistant could not answer: what is missing in resources/help/guia.md (admin) */
function PendingQuestions() {
    const [questions, setQuestions] = useState(null);
    const [error, setError] = useState('');
    useEffect(() => {
        apiFetch('/api/help/questions').then(({ ok, json }) => (ok ? setQuestions(json.questions) : setError(json?.message || 'No se pudieron cargar.')))
            .catch(() => setError('No se pudieron cargar.'));
    }, []);
    const remove = async (id) => {
        const { ok, status } = await apiFetch(`/api/help/questions/${id}`, { method: 'DELETE' }).catch(() => ({ ok: false }));
        if (ok || status === 404) setQuestions((prev) => prev.filter((q) => q.id !== id));
        else setError('No se pudo quitar. Probá de nuevo.');
    };

    return (
        <div className="flex-1 overflow-y-auto p-4 space-y-2 text-xs text-stone-700 dark:text-zinc-200">
            <p className="text-stone-500 dark:text-zinc-400">Lo que preguntaron y la guía todavía no explica. Quitá las que ya completaste.</p>
            {error && <p className="text-rose-600 dark:text-rose-400">{error}</p>}
            {!questions && !error && <p>Cargando…</p>}
            {questions?.length === 0 && <p>No hay preguntas sin respuesta.</p>}
            {questions?.map((q) => (
                <div key={q.id} className="flex items-start gap-2 p-3 rounded-xl border border-stone-200 dark:border-zinc-800">
                    <div className="flex-1 min-w-0">
                        <div className="font-semibold break-words">{q.question}</div>
                        <div className="text-[11px] text-stone-500 dark:text-zinc-400 mt-0.5">
                            {[ROLE_LABEL[q.role], q.screen, q.times > 1 && `${q.times} veces`].filter(Boolean).join(' · ')}
                        </div>
                    </div>
                    <button type="button" onClick={() => remove(q.id)} title="Ya está en la guía: quitar" aria-label="Quitar pregunta" className="p-1.5 rounded-lg text-stone-400 hover:text-emerald-600 hover:bg-emerald-50 dark:hover:bg-emerald-950/40 cursor-pointer">
                        <Check className="w-4 h-4" />
                    </button>
                </div>
            ))}
        </div>
    );
}

/**
 * WeddingBot, the floating help chat, on every screen of the panel: how the system is used, and figures of the active event (the
 * server writes those: they never go to the AI). onGo opens the screen an answer talks about.
 */
export default function HelpAssistant({ role, screen, eventId = null, onGo }) {
    const [open, setOpen] = useState(false);
    const [showPending, setShowPending] = useState(false);
    const [messages, setMessages] = useState([]); // { role, content, screen?, error? }
    const [text, setText] = useState('');
    const [loading, setLoading] = useState(false);
    const endRef = useRef(null);
    const inputRef = useRef(null);
    const chatRef = useRef(0); // "Nueva consulta" while an answer is on its way: that answer is dropped

    useEffect(() => {
        if (open && !showPending) endRef.current?.scrollIntoView({ block: 'end' });
    }, [messages, loading, open, showPending]);
    useEffect(() => {
        if (open && !showPending) inputRef.current?.focus();
    }, [open, showPending]);

    const ask = async (question) => {
        const clean = question.trim();
        if (!clean || loading) return;
        const chat = chatRef.current;
        const history = messages.filter((m, i) => !m.error && !messages[i + 1]?.error).slice(-6).map((m) => ({ role: m.role, content: m.data ? '(El sistema mostró el dato pedido.)' : m.content }));
        setMessages((prev) => [...prev, { role: 'user', content: clean }]);
        setText('');
        setLoading(true);
        const { ok, json } = await apiFetch('/api/help/ask', { method: 'POST', body: JSON.stringify({ question: clean, screen, event_id: eventId, history }) })
            .catch(() => ({ ok: false }));
        if (chat !== chatRef.current) return;
        setLoading(false);
        setMessages((prev) => [...prev, ok && json?.answer
            ? { role: 'assistant', content: json.answer, screen: json.screen, data: json.kind === 'data' }
            : { role: 'assistant', content: json?.message || 'No se pudo consultar. Revisá tu conexión y probá de nuevo.', error: true }]);
    };

    const reset = () => {
        chatRef.current += 1;
        setMessages([]);
        setLoading(false);
        setShowPending(false);
    };

    const go = (id) => {
        onGo(id);
        if (window.innerWidth < 1024) setOpen(false);
    };

    // The chats have their "send" button in that corner
    const corner = ['messages', 'whatsapp'].includes(screen) ? 'bottom-28' : 'bottom-6';

    if (!open) {
        return (
            <button
                type="button"
                onClick={() => setOpen(true)}
                title={`Preguntale a ${BOT_NAME}`}
                aria-label={`Preguntale a ${BOT_NAME}`}
                className={`group fixed ${corner} right-5 z-40 flex flex-col items-center rounded-2xl transition-transform duration-300 hover:-translate-y-1 hover:scale-105 cursor-pointer print:hidden`}
            >
                <WeddingBot className="w-20 h-20 sm:w-[88px] sm:h-[88px]" />
                <span className="-mt-2 relative z-10 px-3 py-1 rounded-full bg-gradient-to-r from-[#2B1820] via-[#3E1F2C] to-[#2B1820] text-amber-100 text-[11px] font-bold border border-amber-200/35 shadow-lg tracking-wide">
                    {BOT_NAME}
                </span>
            </button>
        );
    }

    const iconButton = 'p-1.5 rounded-lg text-amber-100/80 hover:text-white hover:bg-white/10 cursor-pointer';
    return (
        <section
            role="dialog"
            aria-label={BOT_NAME}
            onKeyDown={(e) => { if (e.key === 'Escape') setOpen(false); }}
            className="fixed bottom-6 right-6 z-40 w-[380px] max-w-[calc(100vw-2rem)] h-[560px] max-h-[calc(100vh-3rem)] flex flex-col rounded-3xl overflow-hidden bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200 dark:border-zinc-800 shadow-2xl font-sans print:hidden"
        >
            <header className="flex items-center gap-2.5 px-4 py-3 bg-[#2B1820] text-white">
                <WeddingBot face className="w-10 h-10" />
                <div className="flex-1 min-w-0">
                    <h2 className="text-sm font-bold leading-tight">{showPending ? 'Preguntas sin respuesta' : BOT_NAME}</h2>
                    <p className="text-[11px] text-amber-100/70">{showPending ? 'Para completar la guía' : 'Tu asistente en el sistema'}</p>
                </div>
                {role === 'admin' && (
                    <button type="button" onClick={() => setShowPending((v) => !v)} aria-pressed={showPending} title={showPending ? 'Volver al chat' : 'Preguntas sin respuesta'} aria-label={showPending ? 'Volver al chat' : 'Preguntas sin respuesta'} className={`${iconButton} ${showPending ? 'bg-white/15' : ''}`}>
                        <ListChecks className="w-4 h-4" />
                    </button>
                )}
                {messages.length > 0 && (
                    <button type="button" onClick={reset} title="Nueva consulta" aria-label="Nueva consulta" className={iconButton}><MessageSquarePlus className="w-4 h-4" /></button>
                )}
                <button type="button" onClick={() => setOpen(false)} title="Cerrar" aria-label={`Cerrar ${BOT_NAME}`} className={iconButton}><X className="w-4 h-4" /></button>
            </header>

            {showPending ? <PendingQuestions /> : (
                <>
                    <div className="flex-1 overflow-y-auto p-4 space-y-3 text-[13px] leading-relaxed" aria-live="polite">
                        {messages.length === 0 && (
                            <div className="space-y-2">
                                <p className="text-stone-600 dark:text-zinc-300">¡Hola! Soy <strong>{BOT_NAME}</strong>. Preguntame cómo se hace algo o un dato del evento. Por ejemplo:</p>
                                {(SUGGESTIONS[screen] || GENERAL[role] || GENERAL.planner).map((q) => (
                                    <button key={q} type="button" onClick={() => ask(q)} className="block w-full text-left px-3 py-2 rounded-xl border border-stone-200 dark:border-zinc-800 text-stone-700 dark:text-zinc-200 hover:border-rose-300 dark:hover:border-amber-200/40 cursor-pointer">
                                        {q}
                                    </button>
                                ))}
                                <p className="text-[11px] text-stone-500 dark:text-zinc-400 pt-1">Responde una inteligencia artificial con la guía del sistema. Los datos los busca el sistema y no se le envían. No hace falta que escribas nombres ni teléfonos.</p>
                            </div>
                        )}
                        {messages.map((m, i) => (
                            <div key={i} className={`flex gap-2 ${m.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                                {m.role !== 'user' && <WeddingBot face animate={false} className="w-7 h-7 mt-1" />}
                                <div className={`max-w-[84%] px-3.5 py-2.5 rounded-2xl break-words ${m.role === 'user'
                                    ? 'bg-[#2B1820] text-amber-50'
                                    : m.error ? 'bg-rose-50 dark:bg-rose-950/40 text-rose-800 dark:text-rose-200' : 'bg-stone-100 dark:bg-zinc-800/80 text-stone-800 dark:text-zinc-100'}`}
                                >
                                    {m.role === 'user' ? m.content : <Rich text={m.content} />}
                                    {m.screen && m.screen.id !== screen && (
                                        <button type="button" onClick={() => go(m.screen.id)} className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold cursor-pointer">
                                            Ir a {m.screen.label} <ArrowRight className="w-3.5 h-3.5" />
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                        {loading && <p className="text-xs text-stone-500 dark:text-zinc-400">Buscando…</p>}
                        <div ref={endRef} />
                    </div>

                    <form onSubmit={(e) => { e.preventDefault(); ask(text); }} className="flex items-center gap-2 p-3 border-t border-stone-200 dark:border-zinc-800">
                        <input
                            ref={inputRef}
                            value={text}
                            onChange={(e) => setText(e.target.value)}
                            maxLength={500}
                            placeholder="Escribí tu pregunta…"
                            aria-label="Tu pregunta"
                            className="flex-1 min-w-0 text-[13px] rounded-xl border border-stone-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-stone-900 dark:text-white px-3 py-2.5 outline-none focus:ring-2 focus:ring-rose-500/25"
                        />
                        <button type="submit" disabled={loading || !text.trim()} aria-label="Enviar pregunta" className="p-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white disabled:opacity-40 cursor-pointer">
                            <Send className="w-4 h-4" />
                        </button>
                    </form>
                </>
            )}
        </section>
    );
}
