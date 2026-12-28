import React from 'react';

export const BOT_NAME = 'WeddingBot';

const FRAMES = {
    idle: '/images/wedding-bot/idle.jpg',
    wave: '/images/wedding-bot/wave.jpg',
    blink: '/images/wedding-bot/blink.jpg',
};

/**
 * 3D WeddingBot avatar for the help chat:
 * - Full floating mode (`face = false`): gentle float, subtle greeting tilt, golden halo,
 *   plus frame-by-frame hand waving and blinking.
 * - Compact avatar (`face = true`): cropped smoothly on her smiling face (blinks in header;
 *   pass `animate={false}` for static message bubbles).
 */
export default function WeddingBot({ face = false, animate = true, className = '' }) {
    const imgBase = face
        ? 'absolute inset-0 w-full h-full object-cover object-[50%_24%] scale-[1.45] select-none pointer-events-none'
        : 'absolute inset-0 w-full h-full object-cover object-center select-none pointer-events-none';

    return (
        <span
            aria-hidden="true"
            className={`relative inline-block shrink-0 ${!face && animate ? 'wedding-bot-float' : ''} ${className}`}
        >
            {/* Soft golden ambient glow behind the floating avatar */}
            {!face && (
                <span
                    className={`pointer-events-none absolute -inset-1 rounded-full bg-gradient-to-tr from-rose-500/45 via-amber-300/45 to-rose-400/40 blur-md ${animate ? 'wedding-bot-halo' : 'opacity-40'}`}
                />
            )}

            <span
                className={`relative block w-full h-full rounded-full overflow-hidden ${
                    face
                        ? 'ring-2 ring-amber-200/45 bg-[#2B1820]'
                        : `ring-[2.5px] ring-amber-200/80 dark:ring-amber-300/70 shadow-[0_10px_28px_rgba(43,24,32,0.45)] bg-[#2B1820] ${animate ? 'wedding-bot-tilt' : ''}`
                }`}
            >
                {/* Base idle frame */}
                <img src={FRAMES.idle} alt="" decoding="async" draggable={false} className={imgBase} />

                {/* Hand-wave frame (full avatar only) */}
                {!face && animate && (
                    <img
                        src={FRAMES.wave}
                        alt=""
                        decoding="async"
                        draggable={false}
                        className={`${imgBase} opacity-0 wedding-bot-wave-frame`}
                    />
                )}

                {/* Eye-blink frame */}
                {animate && (
                    <img
                        src={FRAMES.blink}
                        alt=""
                        decoding="async"
                        draggable={false}
                        className={`${imgBase} opacity-0 wedding-bot-blink-frame`}
                    />
                )}
            </span>

            {/* Online/ready indicator dot on the floating avatar */}
            {!face && (
                <span className="pointer-events-none absolute top-0.5 right-0.5 flex h-3.5 w-3.5">
                    <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75" />
                    <span className="relative inline-flex rounded-full h-3.5 w-3.5 bg-emerald-500 ring-2 ring-white dark:ring-[#141012]" />
                </span>
            )}
        </span>
    );
}
