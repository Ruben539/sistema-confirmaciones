import React, { useRef } from 'react';
import { ExternalLink, RotateCcw } from 'lucide-react';
import { findBadBraces } from './SendReviewModal';
import { EXTERNAL_FIRST_TEXT, askedData, asksAttendance, externalFirstMessage } from '../externalInvitation';

const PLACEHOLDERS = [
    { key: 'nombre', label: 'Nombre' },
    { key: 'pareja', label: 'Anfitriones' },
    { key: 'link', label: 'Link' },
    { key: 'pedido', label: 'Opciones y datos' },
    { key: 'lugar', label: 'Ubicación' },
];
const KNOWN = [...PLACEHOLDERS, { key: 'lugares' }, { key: 'fecha_limite' }];

// Form state from a saved event, and back to what the server saves (off = without link; the text is kept)
export const readExternalInvitation = (event) => ({
    enabled: Boolean(event?.external_invitation_url),
    url: event?.external_invitation_url || '',
    text: event?.external_invitation_text || EXTERNAL_FIRST_TEXT,
});
export const externalInvitationPayload = ({ enabled, url, text }) => ({
    external_invitation_url: enabled ? url.trim() : null,
    // The usual text isn't saved: it follows any later improvement
    external_invitation_text: text.trim() && text.trim() !== EXTERNAL_FIRST_TEXT ? text.trim() : null,
});
export const externalInvitationError = ({ enabled, url, text }) => {
    if (!enabled) return null;
    if (!url.trim()) return 'Cargá el link de la invitación digital externa.';
    const braces = findBadBraces(text, KNOWN);
    return braces ? `En el mensaje de la invitación externa, «${braces}» le llegaría al invitado con las llaves.` : null;
};

/**
 * The client already has a digital invitation made elsewhere: its link and the first WhatsApp message, with its
 * preview. What the bot asks is chosen in RsvpFieldsPicker (rsvpFields).
 */
export default function ExternalInvitationPicker({ value, onChange, rsvpFields, hosts, location, hasDigitalInvitation = false }) {
    const textRef = useRef(null);
    const set = (patch) => onChange({ ...value, ...patch });
    const enabled = value.enabled && !hasDigitalInvitation;
    const asked = askedData(rsvpFields);
    const buttons = asksAttendance(rsvpFields);
    const badBraces = findBadBraces(value.text, KNOWN);
    const url = value.url.trim();
    const shownUrl = !url ? 'https://…' : /^[a-z][a-z0-9+.-]*:\/\//i.test(url) ? url : `https://${url}`;

    const insert = (key) => {
        const el = textRef.current;
        const start = el?.selectionStart ?? value.text.length;
        const end = el?.selectionEnd ?? start;
        set({ text: `${value.text.slice(0, start)}{${key}}${value.text.slice(end)}`.slice(0, 600) });
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(start + key.length + 2, start + key.length + 2);
        });
    };

    return (
        <div className="p-3 rounded-xl bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 space-y-3">
            <label className={`flex items-start gap-2.5 ${hasDigitalInvitation ? 'opacity-50' : 'cursor-pointer'}`}>
                <input
                    type="checkbox"
                    checked={enabled}
                    disabled={hasDigitalInvitation}
                    onChange={(e) => set({ enabled: e.target.checked })}
                    className="mt-0.5 rounded border-zinc-300 text-emerald-600 focus:ring-emerald-500"
                />
                <span>
                    <span className="text-xs font-semibold text-zinc-800 dark:text-zinc-200 flex items-center gap-1.5"><ExternalLink className="w-3.5 h-3.5 text-emerald-500" /> Ya tiene una invitación digital externa</span>
                    <span className="text-[11px] text-zinc-500 dark:text-zinc-400">
                        {hasDigitalInvitation
                            ? 'No aplica: este evento usa nuestra Invitación Digital.'
                            : 'Los datos del evento están en ese link y el bot lo recuerda. Abajo marcás si el invitado responde si va o no va, y qué datos se le piden.'}
                    </span>
                </span>
            </label>

            {enabled && (
                <>
                    <div>
                        <label htmlFor="external-url" className="block text-xs font-semibold text-zinc-700 dark:text-zinc-300 mb-1">Link de la invitación</label>
                        <input
                            id="external-url"
                            type="text"
                            inputMode="url"
                            required
                            maxLength={300}
                            value={value.url}
                            onChange={(e) => set({ url: e.target.value })}
                            placeholder="https://…"
                            className="w-full text-xs rounded-xl border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-900 dark:text-white p-2.5 outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                    </div>
                    <div>
                        <div className="flex items-center justify-between gap-2 mb-1">
                            <label htmlFor="external-text" className="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Primer mensaje de WhatsApp</label>
                            {value.text !== EXTERNAL_FIRST_TEXT && (
                                <button type="button" onClick={() => set({ text: EXTERNAL_FIRST_TEXT })} className="flex items-center gap-1 text-[11px] font-bold text-zinc-500 hover:text-zinc-700 dark:hover:text-zinc-300">
                                    <RotateCcw className="w-3.5 h-3.5" /> Usar el original
                                </button>
                            )}
                        </div>
                        <textarea
                            id="external-text"
                            ref={textRef}
                            rows={6}
                            maxLength={600}
                            value={value.text}
                            onChange={(e) => set({ text: e.target.value })}
                            className="w-full text-xs rounded-xl border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-900 dark:text-white p-2.5 outline-none focus:ring-2 focus:ring-emerald-500"
                        />
                        <div className="flex flex-wrap gap-1 mt-1">
                            {PLACEHOLDERS.map((p) => (
                                <button key={p.key} type="button" onClick={() => insert(p.key)} title={`Insertar {${p.key}}`} className="px-2 py-0.5 rounded-lg bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 text-[10px] font-semibold text-zinc-600 dark:text-zinc-300 hover:border-emerald-400">
                                    {p.label}
                                </button>
                            ))}
                        </div>
                        {badBraces && <p className="text-[11px] font-bold text-red-600 dark:text-red-400 mt-1.5">«{badBraces}» le llegaría al invitado con las llaves. Usá los botones de arriba.</p>}
                        {!value.text.includes('{pedido}') && (
                            <p className="text-[11px] font-semibold text-amber-700 dark:text-amber-400 mt-1.5">El texto no usa «Opciones y datos»: revisá que diga {buttons ? 'cómo responder (1 / 2) y ' : ''}qué datos mandar.</p>
                        )}
                    </div>
                    <div>
                        <div className="text-xs font-semibold text-zinc-700 dark:text-zinc-300 mb-1">{buttons ? 'Así le llega por el bot' : 'Así le llega'}</div>
                        <div className="rounded-2xl bg-[#e7ddd3] dark:bg-zinc-950 p-3">
                            <div data-testid="external-preview" className="max-w-[95%] ml-auto bg-[#d9fdd3] dark:bg-emerald-900/60 text-zinc-900 dark:text-white rounded-xl rounded-tr-sm p-3 text-xs whitespace-pre-line break-words shadow-sm">
                                {externalFirstMessage({
                                    text: value.text,
                                    url: shownUrl,
                                    missing: asked,
                                    confirmed: !buttons,
                                    values: { nombre: 'Mirtha Noguera', pareja: hosts || 'los anfitriones', lugar: location || 'Por confirmar', lugares: '1 persona', fecha_limite: 'la fecha indicada' },
                                })}
                            </div>
                        </div>
                        <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1">
                            Si un invitado ya tiene el dato cargado, no se le pide. {!buttons && 'Por el WhatsApp oficial llega dentro del aviso aprobado por Meta, en un solo párrafo y sin la imagen.'}
                        </p>
                    </div>
                    {buttons && (
                        <div>
                            <div className="text-xs font-semibold text-zinc-700 dark:text-zinc-300 mb-1">Así le llega por el WhatsApp oficial</div>
                            <div className="rounded-2xl bg-[#e7ddd3] dark:bg-zinc-950 p-3">
                                <div data-testid="external-official" className="max-w-[95%] ml-auto text-xs text-zinc-900 dark:text-white break-words">
                                    <div className="bg-[#d9fdd3] dark:bg-emerald-900/60 rounded-xl rounded-tr-sm p-3 whitespace-pre-line shadow-sm">
                                        {`¡Hola Mirtha! 💌 ${hosts || 'Los anfitriones'} te invitan a su celebración ✨\n\nLugar: ${location ? `${location} · Todos` : 'Todos'} los datos están en tu invitación digital: ${shownUrl}\nLugares reservados: 1 persona`}
                                    </div>
                                    <div className="grid grid-cols-2 gap-1 mt-1 text-center font-bold text-sky-700 dark:text-sky-300">
                                        {['Sí', 'No'].map((b) => <span key={b} className="rounded-lg bg-white dark:bg-zinc-800 py-1.5 shadow-sm">{b}</span>)}
                                    </div>
                                </div>
                            </div>
                            <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1">
                                Es la invitación que ya tenés aprobada en Meta (vista aproximada): su texto es fijo, así que lo que edites arriba vale solo para el bot. Al tocar «Sí» queda confirmado y ahí se le piden los datos que falten.
                            </p>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
