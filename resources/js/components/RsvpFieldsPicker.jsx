import React from 'react';

// Event options (event.rsvp_fields) with their defaults. The menu question is on unless it was turned off:
// events saved before the option existed keep asking it.
export const readRsvpFields = (saved) => ({
    document: Boolean(saved?.document),
    companions: Boolean(saved?.companions),
    bot_document: Boolean(saved?.bot_document),
    bot_document_only: Boolean(saved?.bot_document_only),
    bot_dietary: saved?.bot_dietary !== false,
});

const WEB_OPTIONS = [
    { key: 'document', label: 'Número de cédula del invitado', hint: 'Obligatorio para confirmar. Si también se piden los acompañantes, se pide la cédula de cada uno (en niños es opcional).' },
    { key: 'companions', label: 'Nombre de cada acompañante', hint: 'Una fila por cada persona confirmada además del invitado.' },
];
const BOT_DIETARY = { key: 'bot_dietary', label: 'Preguntar por restricciones alimentarias', hint: 'Al confirmar, el bot pregunta si es celíaco, vegetariano, etc. Si está desactivado y el invitado lo cuenta igual, queda visible en «Mensajes».' };
const BOT_DOCUMENT = { key: 'bot_document', label: 'Pedir la cédula', hint: 'Si el invitado manda su cédula en cualquier momento, el bot la guarda (podés pedirla en el texto de la invitación). Si confirma respondiendo al bot, además se la pide al terminar. Solo la del invitado.' };
const BOT_DOCUMENT_ONLY = { key: 'bot_document_only', label: 'El bot solo recibe la cédula (la asistencia se confirma por otro medio)', hint: 'Para invitaciones con un enlace externo: el bot no pregunta asistencia, cantidad ni menú y solo habla de la cédula. Al registrarla (o si ya venía en el Excel) el chat automático termina: lo demás queda en «Mensajes» para responder a mano. No se envían recordatorios ni se cancelan pendientes al vencer el plazo.' };

/** What is asked to the guest when confirming: on the web page and by the WhatsApp bot. */
export default function RsvpFieldsPicker({ value, onChange }) {
    const toggle = (key, checked) => onChange({
        ...value,
        [key]: checked,
        // "Only the ID number" is a variant of asking for it
        ...(key === 'bot_document' && !checked ? { bot_document_only: false } : {}),
    });

    const option = ({ key, label, hint }, { nested = false, disabled = false } = {}) => (
        <label
            key={key}
            className={`flex items-start gap-2.5 ${disabled ? 'opacity-50' : 'cursor-pointer'} ${nested ? 'ml-6 pl-3 border-l-2 border-emerald-200 dark:border-emerald-800' : ''}`}
        >
            <input
                type="checkbox"
                checked={Boolean(value[key]) && !disabled}
                disabled={disabled}
                onChange={(e) => toggle(key, e.target.checked)}
                className="mt-0.5 rounded border-zinc-300 text-emerald-600 focus:ring-emerald-500"
            />
            <span>
                <span className="text-xs font-semibold text-zinc-800 dark:text-zinc-200 block">{label}</span>
                <span className="text-[11px] text-zinc-500 dark:text-zinc-400">{hint}</span>
            </span>
        </label>
    );
    const group = 'space-y-2 p-3 rounded-xl bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700';
    const title = 'block text-xs font-semibold text-zinc-700 dark:text-zinc-300 mb-1';

    return (
        <div className="space-y-3">
            <div>
                <span className={title}>Qué pregunta el chatbot de WhatsApp</span>
                <div className={group}>
                    {option(BOT_DIETARY, { disabled: value.bot_document_only })}
                    {option(BOT_DOCUMENT)}
                    {value.bot_document && option(BOT_DOCUMENT_ONLY, { nested: true })}
                </div>
                <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1">
                    No aplica con Invitación Digital: ahí el invitado confirma en la página y el bot no interviene.
                </p>
            </div>
            <div>
                <span className={title}>Qué se pide en la página de confirmación</span>
                <div className={group}>{WEB_OPTIONS.map((o) => option(o))}</div>
            </div>
            <p className="text-[11px] text-zinc-500 dark:text-zinc-400">Todo se guarda en la lista de invitados.</p>
        </div>
    );
}
