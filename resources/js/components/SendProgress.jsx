import React from 'react';
import { CheckCircle2, MapPin, BellRing, Send, Pencil, Square } from 'lucide-react';

const KINDS = {
    invitation: { icon: Send, sending: 'Enviando invitaciones', done: 'Invitaciones enviadas' },
    reminder: { icon: BellRing, sending: 'Enviando recordatorios', done: 'Recordatorios enviados' },
    location: { icon: MapPin, sending: 'Enviando la ubicación corregida', done: 'Ubicación corregida enviada' },
    corrections: { icon: Pencil, sending: 'Enviando correcciones de cantidad', done: 'Correcciones de cantidad enviadas' },
};

export const sendLabel = (send) => (KINDS[send.mode] || { sending: 'Enviando mensajes', done: 'Mensajes enviados' })[send.finished ? 'done' : 'sending'];

export const sendDetail = (send) => {
    const parts = [`${send.sent} de ${send.total} enviados`];
    if (send.failed) parts.push(`${send.failed} con error`);
    if (send.skipped) parts.push(`${send.skipped} ya no hacía falta o no salió`);
    if (send.finished) return parts.join(' · ');
    const next = send.next_at ? new Date(send.next_at).toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' }) : null;
    parts.push((send.worker_down && '⚠️ El procesador de envíos no está funcionando en el servidor: no sale ningún mensaje')
        || send.waiting || (next ? `próximo a las ${next}` : 'enviando ahora…'));
    return parts.join(' · ');
};

export const SendBar = ({ send }) => (
    <div
        role="progressbar"
        aria-label={sendLabel(send)}
        aria-valuenow={send.percent}
        aria-valuemin={0}
        aria-valuemax={100}
        className="h-2 rounded-full bg-emerald-100 dark:bg-emerald-950 overflow-hidden"
    >
        <div className={`h-full rounded-full transition-all duration-500 ${send.worker_down ? 'bg-rose-500' : 'bg-emerald-500'}`} style={{ width: `${send.percent}%` }} />
    </div>
);

/** Percentage of each background send of the event (they run on the server, with the panel closed too). */
export default function SendProgress({ sends = [], onStop }) {
    if (!sends.length) return null;
    const running = sends.some((s) => s.active);

    return (
        <div data-testid="send-progress" className="rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-emerald-200 dark:border-emerald-900/70 p-5 shadow-sm space-y-4 font-sans">
            {sends.map((send) => {
                const Icon = send.finished ? CheckCircle2 : (KINDS[send.mode]?.icon || Send);
                return (
                    <div key={send.mode} className="space-y-1.5">
                        <div className="flex items-center justify-between gap-3">
                            <span className="flex items-center gap-2 text-sm font-bold text-stone-900 dark:text-white">
                                <Icon className="w-4 h-4 text-emerald-600 dark:text-emerald-400 shrink-0" /> {sendLabel(send)}
                            </span>
                            <span className="text-lg font-black text-emerald-600 dark:text-emerald-400 tabular-nums">{send.percent}%</span>
                        </div>
                        <SendBar send={send} />
                        <p className={`text-[11px] ${send.worker_down ? 'font-semibold text-rose-600 dark:text-rose-400' : 'text-stone-500 dark:text-zinc-400'}`}>{sendDetail(send)}</p>
                    </div>
                );
            })}
            {running && (
                <div className="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-stone-100 dark:border-zinc-800">
                    <span className="text-[11px] text-stone-500 dark:text-zinc-400">Podés cerrar las ventanas o el navegador: el envío sigue solo.</span>
                    <button
                        type="button"
                        onClick={onStop}
                        className="flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-stone-200 dark:border-zinc-700 text-xs font-semibold text-stone-600 dark:text-zinc-300 hover:border-rose-300 hover:text-rose-600 transition-colors cursor-pointer"
                    >
                        <Square className="w-3 h-3" /> Detener envíos
                    </button>
                </div>
            )}
        </div>
    );
}
