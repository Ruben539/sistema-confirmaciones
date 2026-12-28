import React from 'react';

export const BOT_NAME = 'WeddingBot';

/** The little person of the help chat: whole body, waving, or only the face (`face`). Decorative: name it outside. */
export default function WeddingBot({ face = false, className = '' }) {
    return (
        <svg viewBox={face ? '17 3 46 46' : '0 0 84 124'} className={className} aria-hidden="true" focusable="false">
            {!face && (
                <>
                    <ellipse cx="40" cy="119" rx="22" ry="3.5" fill="#000" opacity=".18" />
                    {/* Legs and shoes */}
                    <path d="M33 86v27M47 86v27" stroke="#3C222D" strokeWidth="10" strokeLinecap="round" />
                    <path d="M25 118c0-5 4-7 8-7s5 3 5 7zM42 118c0-4 1-7 5-7s8 2 8 7z" fill="#1C0F15" />
                    {/* Waving arm, behind the jacket */}
                    <g className="wedding-bot-arm">
                        <path d="M56 58 70 40" stroke="#9F1D42" strokeWidth="9" strokeLinecap="round" />
                        <path d="M69.5 40.5 71 38.5" stroke="#FFF" strokeWidth="9" strokeLinecap="round" />
                        <circle cx="73" cy="33" r="5.5" fill="#F2BE98" />
                        <path d="M70 30l-2-5M73.5 28.5V22.5M77 30l2.5-4.5" stroke="#F2BE98" strokeWidth="3" strokeLinecap="round" />
                    </g>
                </>
            )}
            {/* Neck, jacket, shirt and bow tie */}
            <path d="M35 42h10v10H35z" fill="#E3A77F" />
            <path d="M22 60c0-8 6-11 13-12h10c7 1 13 4 13 12v28c0 3-2 4-4 4H26c-2 0-4-1-4-4z" fill="#BE1F4B" />
            <path d="M33 48h14l-7 22z" fill="#FFF" />
            <path d="M33 48l7 22-10-10zM47 48l-7 22 10-10z" fill="#9F1D42" />
            <path d="M40 51.5l-6-3v6zM40 51.5l6-3v6z" fill="#F5C451" />
            {!face && (
                <>
                    <circle cx="40" cy="76" r="1.5" fill="#F5C451" />
                    <circle cx="40" cy="83" r="1.5" fill="#F5C451" />
                    {/* Arm with the guest list */}
                    <path d="M25 60 18 76l9 4" stroke="#9F1D42" strokeWidth="9" strokeLinecap="round" strokeLinejoin="round" fill="none" />
                    <rect x="20" y="66" width="16" height="21" rx="2" fill="#F5C451" />
                    <rect x="22" y="69" width="12" height="16" rx="1" fill="#FFF" />
                    <path d="M24 73l1.5 1.5 2.5-3M24 79.5l1.5 1.5 2.5-3M30 73.5h2.5M30 80h2.5" stroke="#BE1F4B" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" fill="none" />
                    <circle cx="28" cy="87" r="4" fill="#F2BE98" />
                </>
            )}
            {/* Head */}
            <circle cx="24" cy="29" r="3.5" fill="#F2BE98" />
            <circle cx="56" cy="29" r="3.5" fill="#F2BE98" />
            <circle cx="40" cy="28" r="16" fill="#F2BE98" />
            <path d="M23.5 27C22 13 31 6 41 6c11 0 17 8 15.5 21-2-5-5-8-8-9-6 4-15 4-20 2-2 1-4 4-5 7z" fill="#6B3A24" />
            <g className="wedding-bot-eyes" fill="#2B1820">
                <circle cx="34" cy="29" r="2.2" />
                <circle cx="46" cy="29" r="2.2" />
            </g>
            <circle cx="30" cy="34.5" r="2.5" fill="#E8879A" opacity=".55" />
            <circle cx="50" cy="34.5" r="2.5" fill="#E8879A" opacity=".55" />
            <path d="M34.5 35.5c2.5 4 8.5 4 11 0z" fill="#FFF" stroke="#8A2C3F" strokeWidth="1.3" strokeLinejoin="round" />
            {/* Headset */}
            <path d="M23 27C22 -2 58 -2 57 27" stroke="#F5C451" strokeWidth="2.5" fill="none" />
            <rect x="20.5" y="25" width="5" height="9" rx="2.5" fill="#F5C451" />
            <rect x="54.5" y="25" width="5" height="9" rx="2.5" fill="#F5C451" />
        </svg>
    );
}
