import React, { useState } from 'react';
import {
    Heart,
    Lock,
    User,
    ArrowRight,
    Sparkles,
    CheckCircle2,
    FileSpreadsheet,
    MessageSquare,
    QrCode,
    Sun,
    Moon,
    Eye,
    EyeOff,
    Users,
} from 'lucide-react';
import { apiFetch } from '../api';

export default function Login({ onLoginSuccess }) {
    const [username, setUsername] = useState('');
    const [password, setPassword] = useState('');
    const [showPassword, setShowPassword] = useState(false);
    const [remember, setRemember] = useState(true);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    const toggleTheme = () => {
        const isDark = document.documentElement.classList.toggle('dark');
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (loading) return;
        setLoading(true);
        setError(null);

        try {
            const { ok, json } = await apiFetch('/api/auth/login', {
                method: 'POST',
                body: JSON.stringify({ username, password, remember }),
            });

            if (ok && json?.user) {
                onLoginSuccess(json.user);
            } else {
                setError(
                    json?.message ||
                    json?.errors?.username?.[0] ||
                    json?.errors?.email?.[0] ||
                    'Usuario o contraseña incorrectos.'
                );
            }
        } catch (err) {
            console.error(err);
            setError('Error al conectar con el servidor. Intentá de nuevo en unos instantes.');
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="min-h-screen relative overflow-hidden flex items-center justify-center p-4 sm:p-6 lg:p-10 font-sans bg-[#FAF6F1] dark:bg-[#0D0A0B] text-stone-900 dark:text-stone-100 transition-colors duration-300">
            {/* Soft Champagne & Rose Ambient Glows */}
            <div className="pointer-events-none absolute -top-32 -left-24 w-[28rem] h-[28rem] rounded-full bg-rose-300/30 dark:bg-rose-900/20 blur-3xl" />
            <div className="pointer-events-none absolute -bottom-36 -right-20 w-[30rem] h-[30rem] rounded-full bg-amber-200/40 dark:bg-amber-900/15 blur-3xl" />
            <div className="pointer-events-none absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[42rem] h-[42rem] rounded-full bg-rose-100/40 dark:bg-rose-950/15 blur-3xl" />

            {/* Subtle Dotted Atelier Texture */}
            <div
                className="pointer-events-none absolute inset-0 opacity-[0.35] dark:opacity-[0.12]"
                style={{
                    backgroundImage: 'radial-gradient(rgba(168, 128, 114, 0.28) 1px, transparent 1px)',
                    backgroundSize: '26px 26px',
                }}
            />

            {/* Theme Toggle */}
            <div className="fixed top-4 right-4 sm:top-6 sm:right-6 z-30">
                <button
                    type="button"
                    onClick={toggleTheme}
                    className="p-2.5 sm:p-3 rounded-full bg-white/85 dark:bg-stone-900/85 backdrop-blur-md border border-stone-200/80 dark:border-stone-800 shadow-md text-stone-700 dark:text-amber-200 hover:border-amber-400/60 hover:scale-105 transition-all"
                    title="Cambiar modo claro / oscuro"
                    aria-label="Cambiar modo claro / oscuro"
                >
                    <Sun className="w-4 h-4 hidden dark:block text-amber-300" />
                    <Moon className="w-4 h-4 block dark:hidden text-stone-700" />
                </button>
            </div>

            {/* Main Atelier Card */}
            <div className="relative z-10 w-full max-w-5xl rounded-[2rem] overflow-hidden shadow-[0_28px_80px_-24px_rgba(48,24,30,0.22)] dark:shadow-[0_32px_90px_-24px_rgba(0,0,0,0.75)] border border-stone-200/80 dark:border-stone-800/90 bg-white/90 dark:bg-[#151113]/95 backdrop-blur-2xl grid grid-cols-1 lg:grid-cols-12">

                {/* ───── Left Column: Editorial Wedding & Event Showcase ───── */}
                <div className="hidden lg:flex lg:col-span-6 relative flex-col justify-between p-10 xl:p-12 text-stone-100 bg-gradient-to-br from-[#2B1820] via-[#1D1116] to-[#120B0E] overflow-hidden">
                    {/* Inner Champagne Hairline Frame */}
                    <div className="pointer-events-none absolute inset-4 rounded-[1.5rem] border border-amber-200/15" />

                    {/* Delicate Decorative Arch & Botanical Filigree SVG */}
                    <svg
                        aria-hidden="true"
                        viewBox="0 0 420 560"
                        fill="none"
                        className="pointer-events-none absolute inset-0 w-full h-full opacity-25"
                        preserveAspectRatio="xMidYMid slice"
                    >
                        <path
                            d="M65 560V210C65 118 130 52 210 52C290 52 355 118 355 210V560"
                            stroke="url(#champagneArch)"
                            strokeWidth="1"
                        />
                        <path
                            d="M84 560V216C84 134 140 72 210 72C280 72 336 134 336 216V560"
                            stroke="url(#champagneArch)"
                            strokeWidth="0.6"
                            strokeDasharray="3 6"
                        />
                        {/* Subtle botanical sprig top-right */}
                        <path
                            d="M342 84C318 104 304 132 296 164M314 114C328 112 340 106 348 96M306 136C292 132 282 122 278 110M301 152C316 150 328 144 336 134"
                            stroke="url(#champagneArch)"
                            strokeWidth="1"
                            strokeLinecap="round"
                        />
                        <defs>
                            <linearGradient id="champagneArch" x1="65" y1="52" x2="355" y2="560" gradientUnits="userSpaceOnUse">
                                <stop stopColor="#F5D7A1" stopOpacity="0.85" />
                                <stop offset="0.55" stopColor="#E7A1B0" stopOpacity="0.45" />
                                <stop offset="1" stopColor="#F5D7A1" stopOpacity="0.1" />
                            </linearGradient>
                        </defs>
                    </svg>

                    {/* Soft Golden Spotlight */}
                    <div className="pointer-events-none absolute -top-16 -right-16 w-72 h-72 rounded-full bg-amber-300/15 blur-3xl" />
                    <div className="pointer-events-none absolute -bottom-20 -left-16 w-72 h-72 rounded-full bg-rose-400/15 blur-3xl" />

                    {/* Top Brand Lockup */}
                    <div className="relative z-10 flex items-center gap-3.5">
                        <div className="w-12 h-12 rounded-2xl bg-gradient-to-br from-amber-200/20 via-rose-300/15 to-transparent border border-amber-200/30 flex items-center justify-center shadow-inner">
                            <Heart className="w-5 h-5 text-amber-200 fill-amber-200/25" />
                        </div>
                        <div>
                            <div className="font-serif-luxury text-lg font-semibold tracking-wide text-amber-50">
                                Wedding Planner Pro
                            </div>
                            <div className="text-[10px] font-semibold uppercase tracking-[0.26em] text-amber-200/75">
                                Atelier de Eventos &amp; RSVP
                            </div>
                        </div>
                    </div>

                    {/* Center Editorial Copy */}
                    <div className="relative z-10 space-y-5 my-8">
                        <div className="font-script-romantic text-3xl xl:text-4xl text-amber-200/95 leading-none">
                            Cada detalle, en perfecta armonía
                        </div>

                        <h2 className="font-serif-luxury text-3xl xl:text-[2.15rem] font-semibold leading-[1.18] tracking-tight text-white">
                            Coordiná bodas y celebraciones inolvidables sin perder un solo invitado.
                        </h2>

                        <p className="text-[13px] leading-relaxed text-stone-300/90 max-w-md">
                            Un espacio diseñado para wedding planners y organizadores: listas desde Excel, confirmaciones automáticas por WhatsApp, mesas y pases QR en tiempo real.
                        </p>

                        {/* Stylized Live Event Serenity Card */}
                        <div className="pt-2">
                            <div className="rounded-2xl bg-white/[0.06] backdrop-blur-md border border-amber-200/15 p-4 space-y-3.5">
                                <div className="flex items-center justify-between text-[11px]">
                                    <span className="inline-flex items-center gap-1.5 font-semibold text-amber-100">
                                        <Sparkles className="w-3.5 h-3.5 text-amber-300" />
                                        Gestión integral del evento
                                    </span>
                                    <span className="px-2 py-0.5 rounded-full bg-emerald-400/15 border border-emerald-300/25 text-emerald-200 text-[10px] font-semibold">
                                        En tiempo real
                                    </span>
                                </div>

                                <div className="grid grid-cols-2 gap-2.5">
                                    <div className="flex items-center gap-2.5 rounded-xl bg-black/20 border border-white/5 px-3 py-2.5">
                                        <MessageSquare className="w-4 h-4 text-emerald-300 shrink-0" />
                                        <div className="min-w-0">
                                            <div className="text-[11px] font-bold text-stone-100 truncate">WhatsApp Bot</div>
                                            <div className="text-[10px] text-stone-400 truncate">Confirmaciones &amp; IA</div>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2.5 rounded-xl bg-black/20 border border-white/5 px-3 py-2.5">
                                        <FileSpreadsheet className="w-4 h-4 text-amber-200 shrink-0" />
                                        <div className="min-w-0">
                                            <div className="text-[11px] font-bold text-stone-100 truncate">Planilla Excel</div>
                                            <div className="text-[10px] text-stone-400 truncate">Validación &amp; grupos</div>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2.5 rounded-xl bg-black/20 border border-white/5 px-3 py-2.5">
                                        <Users className="w-4 h-4 text-rose-300 shrink-0" />
                                        <div className="min-w-0">
                                            <div className="text-[11px] font-bold text-stone-100 truncate">Plano de Mesas</div>
                                            <div className="text-[10px] text-stone-400 truncate">Salón &amp; menús</div>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2.5 rounded-xl bg-black/20 border border-white/5 px-3 py-2.5">
                                        <QrCode className="w-4 h-4 text-amber-300 shrink-0" />
                                        <div className="min-w-0">
                                            <div className="text-[11px] font-bold text-stone-100 truncate">Pases con QR</div>
                                            <div className="text-[10px] text-stone-400 truncate">Recepción sin filas</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Footer */}
                    <div className="relative z-10 flex items-center justify-between text-[11px] text-stone-400/90 pt-4 border-t border-amber-200/10">
                        <span>© {new Date().getFullYear()} Wedding Planner Pro</span>
                        <span className="inline-flex items-center gap-1 text-amber-200/80">
                            <CheckCircle2 className="w-3.5 h-3.5" /> Acceso privado
                        </span>
                    </div>
                </div>

                {/* ───── Right Column: Refined Login Form ───── */}
                <div className="lg:col-span-6 p-7 sm:p-10 xl:p-12 flex flex-col justify-center">
                    {/* Mobile Compact Brand Banner */}
                    <div className="lg:hidden mb-7 pb-6 border-b border-stone-200/80 dark:border-stone-800 flex items-center gap-3.5">
                        <div className="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#2B1820] to-[#4A2533] border border-amber-300/30 flex items-center justify-center shadow-md shrink-0">
                            <Heart className="w-5 h-5 text-amber-200 fill-amber-200/25" />
                        </div>
                        <div className="min-w-0">
                            <div className="font-serif-luxury text-lg font-bold text-stone-900 dark:text-amber-50 leading-tight truncate">
                                Wedding Planner Pro
                            </div>
                            <div className="text-[10px] font-semibold uppercase tracking-[0.22em] text-rose-700/80 dark:text-amber-200/70">
                                Atelier de Eventos &amp; RSVP
                            </div>
                        </div>
                    </div>

                    <div className="max-w-sm w-full mx-auto space-y-6">
                        {/* Form Heading */}
                        <div className="space-y-2">
                            <div className="inline-flex items-center gap-2 text-[10px] font-bold uppercase tracking-[0.26em] text-rose-700 dark:text-amber-300/90">
                                <span className="w-5 h-px bg-rose-400/70 dark:bg-amber-300/60" />
                                Acceso al panel
                            </div>
                            <h1 className="font-serif-luxury text-3xl font-semibold text-stone-900 dark:text-white tracking-tight">
                                Te damos la bienvenida
                            </h1>
                            <p className="text-xs sm:text-[13px] text-stone-500 dark:text-stone-400 leading-relaxed">
                                Ingresá tus credenciales para coordinar tus eventos, invitados y confirmaciones.
                            </p>
                        </div>

                        {/* Error Alert */}
                        {error && (
                            <div
                                role="alert"
                                className="p-3.5 rounded-2xl bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-900/60 text-rose-800 dark:text-rose-200 text-xs font-medium leading-relaxed"
                            >
                                {error}
                            </div>
                        )}

                        {/* Form */}
                        <form onSubmit={handleSubmit} className="space-y-4">
                            <div className="space-y-1.5">
                                <label
                                    htmlFor="login-username"
                                    className="block text-[11px] font-bold uppercase tracking-wider text-stone-600 dark:text-stone-300"
                                >
                                    Usuario
                                </label>
                                <div className="relative">
                                    <User className="w-4 h-4 text-stone-400 dark:text-stone-500 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                    <input
                                        id="login-username"
                                        type="text"
                                        required
                                        autoComplete="username"
                                        value={username}
                                        onChange={(e) => setUsername(e.target.value)}
                                        placeholder="Tu nombre de usuario"
                                        className="w-full text-sm rounded-2xl border border-stone-200 dark:border-stone-700/90 bg-stone-50/70 dark:bg-stone-900/80 text-stone-900 dark:text-white placeholder:text-stone-400 dark:placeholder:text-stone-500 py-3.5 pl-10 pr-4 font-medium focus:bg-white dark:focus:bg-stone-900 focus:border-rose-400 dark:focus:border-amber-300/70 focus:ring-4 focus:ring-rose-500/10 dark:focus:ring-amber-300/10 outline-none transition-all"
                                    />
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <label
                                    htmlFor="login-password"
                                    className="block text-[11px] font-bold uppercase tracking-wider text-stone-600 dark:text-stone-300"
                                >
                                    Contraseña
                                </label>
                                <div className="relative">
                                    <Lock className="w-4 h-4 text-stone-400 dark:text-stone-500 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                    <input
                                        id="login-password"
                                        type={showPassword ? 'text' : 'password'}
                                        required
                                        autoComplete="current-password"
                                        value={password}
                                        onChange={(e) => setPassword(e.target.value)}
                                        placeholder="••••••••"
                                        className="w-full text-sm rounded-2xl border border-stone-200 dark:border-stone-700/90 bg-stone-50/70 dark:bg-stone-900/80 text-stone-900 dark:text-white placeholder:text-stone-400 dark:placeholder:text-stone-500 py-3.5 pl-10 pr-11 font-medium focus:bg-white dark:focus:bg-stone-900 focus:border-rose-400 dark:focus:border-amber-300/70 focus:ring-4 focus:ring-rose-500/10 dark:focus:ring-amber-300/10 outline-none transition-all"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setShowPassword(!showPassword)}
                                        className="absolute right-3 top-1/2 -translate-y-1/2 text-stone-400 hover:text-stone-700 dark:hover:text-amber-200 transition-colors p-1.5 rounded-lg"
                                        title={showPassword ? 'Ocultar contraseña' : 'Ver contraseña'}
                                        aria-label={showPassword ? 'Ocultar contraseña' : 'Ver contraseña'}
                                    >
                                        {showPassword ? (
                                            <EyeOff className="w-4 h-4 text-rose-500 dark:text-amber-300" />
                                        ) : (
                                            <Eye className="w-4 h-4" />
                                        )}
                                    </button>
                                </div>
                            </div>

                            <div className="flex items-center justify-between pt-0.5">
                                <label className="flex items-center gap-2.5 cursor-pointer text-xs font-medium text-stone-600 dark:text-stone-400 select-none">
                                    <input
                                        type="checkbox"
                                        checked={remember}
                                        onChange={(e) => setRemember(e.target.checked)}
                                        className="w-4 h-4 rounded border-stone-300 dark:border-stone-700 text-rose-600 dark:text-amber-400 focus:ring-rose-500/30 bg-white dark:bg-stone-900"
                                    />
                                    <span>Mantener sesión iniciada</span>
                                </label>
                            </div>

                            <button
                                type="submit"
                                disabled={loading}
                                className="group relative w-full py-3.5 px-5 rounded-2xl bg-gradient-to-r from-[#2B1820] via-[#4A2030] to-[#2B1820] dark:from-amber-200 dark:via-[#F1D5A5] dark:to-amber-200 text-amber-50 dark:text-[#1D1116] hover:brightness-110 text-xs font-extrabold tracking-[0.16em] uppercase transition-all shadow-lg shadow-rose-950/20 dark:shadow-amber-950/30 active:scale-[0.99] disabled:opacity-60 flex items-center justify-center gap-2.5 cursor-pointer"
                            >
                                <span>{loading ? 'Ingresando...' : 'Ingresar al Panel'}</span>
                                {!loading && (
                                    <ArrowRight className="w-4 h-4 transition-transform duration-200 group-hover:translate-x-1" />
                                )}
                            </button>
                        </form>

                        {/* Subtle Reassurance Footer */}
                        <div className="pt-4 border-t border-stone-200/70 dark:border-stone-800/80 text-center space-y-1">
                            <p className="text-[11px] text-stone-400 dark:text-stone-500">
                                Acceso exclusivo para planners, anfitrionas y administradores.
                            </p>
                            <p className="lg:hidden text-[10px] text-stone-400/80 dark:text-stone-600">
                                © {new Date().getFullYear()} Wedding Planner Pro
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
