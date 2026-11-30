import React, { useEffect, useRef, useState } from 'react';
import { Smartphone, Download, Upload, Trash2, ShieldCheck, Sparkles, FileUp, Info } from 'lucide-react';
import { apiFetch } from '../api';

const formatSize = (bytes) => (bytes ? `${(bytes / (1024 * 1024)).toFixed(1)} MB` : '');
const formatDate = (iso) => (iso ? new Date(iso).toLocaleDateString('es-ES', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '');

const inputClass = 'w-full text-xs rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 text-zinc-900 dark:text-white p-3 font-medium outline-none focus:ring-2 focus:ring-rose-500';

/**
 * "Aplicación": download the Wedding Check Android app. The admin uploads new versions here;
 * planners and hostesses see the newest one and get a notice in the panel when it changes.
 */
export default function AppReleases({ user, showToast, onReleasesChanged }) {
    const isAdmin = user?.role === 'admin';
    const [latest, setLatest] = useState(null);
    const [releases, setReleases] = useState([]);
    const [loading, setLoading] = useState(true);

    const [file, setFile] = useState(null);
    const [version, setVersion] = useState('');
    const [notes, setNotes] = useState('');
    const [progress, setProgress] = useState(null);
    const [error, setError] = useState(null);
    const fileRef = useRef(null);

    const load = async () => {
        const { ok, json } = await apiFetch('/api/app-releases');
        if (ok && json) {
            setLatest(json.latest);
            setReleases(json.releases || []);
        }
        setLoading(false);
    };

    useEffect(() => {
        load();
    }, []);

    const handleDownload = () => {
        // Same-origin link with the session cookie: the browser saves the APK; the server marks it as seen
        window.location.href = latest.download_url;
        setTimeout(() => onReleasesChanged && onReleasesChanged(), 1500);
    };

    // The APK goes from the browser straight to Google Drive (never through the server, so there is
    // no PHP/nginx size limit): 1) ask the server for a Drive upload URL, 2) PUT the file there
    // (XMLHttpRequest to show progress), 3) register the version with the Drive file id.
    const uploadToDrive = (uploadUrl, apk) =>
        new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', uploadUrl);
            xhr.setRequestHeader('Content-Type', 'application/vnd.android.package-archive');
            xhr.upload.onprogress = (evt) => {
                if (evt.lengthComputable) setProgress(Math.round((evt.loaded / evt.total) * 100));
            };
            xhr.onload = () => {
                let json = null;
                try { json = JSON.parse(xhr.responseText); } catch { /* not JSON */ }
                if (xhr.status >= 200 && xhr.status < 300 && json?.id) resolve(json.id);
                else reject(new Error('Google Drive rechazó la subida del archivo.'));
            };
            xhr.onerror = () => reject(new Error('Se perdió la conexión durante la subida a Google Drive.'));
            xhr.send(apk);
        });

    const handleUpload = async (e) => {
        e.preventDefault();
        if (!file) return;
        setError(null);
        setProgress(0);

        try {
            const session = await apiFetch('/api/app-releases/upload-session', {
                method: 'POST',
                body: JSON.stringify({ file_name: file.name, file_size: file.size }),
            });
            if (!session.ok || !session.json?.upload_url) {
                throw new Error(session.json?.errors ? Object.values(session.json.errors).flat()[0] : session.json?.message || 'No se pudo iniciar la subida.');
            }

            const driveFileId = await uploadToDrive(session.json.upload_url, file);

            setProgress(100);
            const { ok, json } = await apiFetch('/api/app-releases', {
                method: 'POST',
                body: JSON.stringify({ drive_file_id: driveFileId, version: version.trim(), notes: notes.trim() || null }),
            });
            if (!ok) {
                throw new Error(json?.errors ? Object.values(json.errors).flat()[0] : json?.message || 'No se pudo registrar la versión.');
            }

            setFile(null);
            setVersion('');
            setNotes('');
            if (fileRef.current) fileRef.current.value = '';
            showToast && showToast(json?.message || 'Versión publicada.');
            load();
            onReleasesChanged && onReleasesChanged();
        } catch (err) {
            setError(err.message);
        } finally {
            setProgress(null);
        }
    };

    const handleDelete = async (release) => {
        if (!window.confirm(`¿Eliminar la versión ${release.version}?`)) return;
        const { ok, json } = await apiFetch(`/api/app-releases/${release.id}`, { method: 'DELETE' });
        if (ok) {
            showToast && showToast(json?.message || 'Versión eliminada.');
            load();
            onReleasesChanged && onReleasesChanged();
        }
    };

    return (
        <div className="space-y-6 animate-fade-in font-sans">
            {/* Editorial Hero Header */}
            <div className="relative rounded-3xl bg-gradient-to-br from-[#2B1820] via-[#1B1015] to-[#110A0D] text-white border border-amber-200/15 shadow-2xl overflow-hidden">
                <div className="pointer-events-none absolute -top-24 -left-20 w-72 h-72 rounded-full bg-rose-500/15 blur-3xl" />
                <div className="pointer-events-none absolute -bottom-24 right-10 w-72 h-72 rounded-full bg-amber-400/10 blur-3xl" />
                <div className="pointer-events-none absolute inset-2.5 rounded-[1.25rem] border border-amber-100/[0.07]" />

                <div className="relative z-10 p-6 sm:p-7 space-y-2">
                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold tracking-[0.18em] uppercase">
                        <Smartphone className="w-3 h-3" /> App Móvil Android
                    </span>
                    <h2 className="font-serif-luxury text-2xl sm:text-3xl font-semibold tracking-tight text-white">
                        Wedding Check
                    </h2>
                    <p className="text-xs text-stone-300/85 max-w-2xl leading-relaxed">
                        Recepción de invitados con escaneo de QR, lista de invitados en tiempo real y timeline del evento desde tu celular Android.
                    </p>
                </div>
            </div>

            {/* Current version */}
            {loading ? (
                <div className="p-12 text-center text-xs text-stone-500">Cargando...</div>
            ) : !latest ? (
                <div className="p-12 text-center bg-[#FFFDFB] dark:bg-[#141012] rounded-3xl border border-stone-200/80 dark:border-zinc-800 text-xs text-stone-500 dark:text-zinc-400 space-y-3">
                    <div className="w-14 h-14 rounded-2xl bg-stone-100 dark:bg-zinc-900 border border-stone-200/80 dark:border-zinc-800 flex items-center justify-center mx-auto">
                        <Smartphone className="w-6 h-6 text-stone-400" />
                    </div>
                    <p className="font-serif-luxury font-semibold text-stone-900 dark:text-stone-100 text-lg">Todavía no hay una versión publicada</p>
                    <p>{isAdmin ? 'Subí el primer APK desde el formulario de abajo.' : 'Cuando el administrador la publique, vas a poder descargarla desde acá.'}</p>
                </div>
            ) : (
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div className="lg:col-span-2 relative overflow-hidden p-6 sm:p-7 rounded-3xl bg-gradient-to-br from-[#3A1E2A] via-[#26141C] to-[#160C10] text-white border border-amber-200/20 shadow-xl space-y-4">
                        <div className="pointer-events-none absolute -bottom-16 -right-16 w-56 h-56 rounded-full bg-amber-400/15 blur-3xl" />
                        <div className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-200/10 border border-amber-200/25 text-amber-200 text-[10px] font-semibold uppercase tracking-[0.18em]">
                            <Sparkles className="w-3.5 h-3.5" /> Última versión disponible
                        </div>
                        <div>
                            <div className="font-serif-luxury text-3xl sm:text-4xl font-semibold text-white">Versión {latest.version}</div>
                            <div className="text-xs text-stone-300/85 mt-1">
                                Publicada el {formatDate(latest.created_at)} · {formatSize(latest.file_size)}
                            </div>
                        </div>
                        {latest.notes && (
                            <div className="p-4 rounded-2xl bg-white/[0.06] border border-white/10 text-xs text-stone-200 leading-relaxed whitespace-pre-line">
                                {latest.notes}
                            </div>
                        )}
                        <button
                            type="button"
                            onClick={handleDownload}
                            className="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-gradient-to-r from-[#F3D299] via-[#E8B872] to-[#E5989B] hover:brightness-105 text-[#1B1015] text-sm font-bold shadow-lg transition-all active:scale-[0.98] cursor-pointer"
                        >
                            <Download className="w-4 h-4" /> Descargar APK
                        </button>
                    </div>

                    <div className="p-6 rounded-3xl bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 shadow-sm space-y-3.5">
                        <div className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-stone-100 flex items-center gap-2">
                            <Info className="w-4 h-4 text-amber-600 dark:text-amber-300" /> Cómo instalarla
                        </div>
                        <ol className="list-decimal pl-4 space-y-2 text-xs text-stone-600 dark:text-zinc-300 leading-relaxed">
                            <li>Abrí esta página desde el <strong>celular Android</strong> e iniciá sesión.</li>
                            <li>Tocá <strong>Descargar APK</strong>.</li>
                            <li>Abrí el archivo descargado. Si Android lo pide, permití <strong>instalar apps de esta fuente</strong>.</li>
                            <li>Ingresá con tu mismo usuario y contraseña del sistema.</li>
                        </ol>
                        <p className="text-[11px] text-stone-400 dark:text-zinc-500">Para actualizar, descargá la nueva versión e instalala encima: no se pierden los datos.</p>
                    </div>
                </div>
            )}

            {/* Admin: upload + history */}
            {isAdmin && (
                <>
                    <form onSubmit={handleUpload} className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 rounded-3xl p-6 space-y-4 shadow-sm">
                        <div className="font-serif-luxury text-lg font-semibold text-stone-900 dark:text-white flex items-center gap-2">
                            <ShieldCheck className="w-4 h-4 text-amber-500" /> Publicar nueva versión
                        </div>
                        <p className="text-xs text-stone-500 dark:text-zinc-400 -mt-2">
                            El APK se sube directo a Google Drive (carpeta privada “Wedding Check - App”): no ocupa espacio en el servidor y no tiene límite de tamaño de subida.
                        </p>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div className="sm:col-span-2">
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Archivo APK</label>
                                <button type="button" onClick={() => fileRef.current?.click()} className={`${inputClass} flex items-center gap-2 text-left cursor-pointer`}>
                                    <FileUp className="w-4 h-4 text-stone-400 shrink-0" />
                                    <span className="truncate">{file ? `${file.name} · ${formatSize(file.size)}` : 'Elegir archivo .apk'}</span>
                                </button>
                                <input ref={fileRef} type="file" accept=".apk,application/vnd.android.package-archive" className="hidden" onChange={(e) => setFile(e.target.files?.[0] || null)} />
                            </div>
                            <div>
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Versión</label>
                                <input required value={version} onChange={(e) => setVersion(e.target.value)} className={inputClass} placeholder="1.2.0" />
                            </div>
                            <div className="sm:col-span-3">
                                <label className="block text-xs font-semibold text-stone-700 dark:text-zinc-300 mb-1.5">Novedades (las ven las planners)</label>
                                <textarea rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} className={inputClass} placeholder="• Acreditación sincronizada entre varias puertas&#10;• Historial de movimientos por invitado" />
                            </div>
                        </div>

                        {progress !== null && (
                            <div className="space-y-1">
                                <div className="h-2 rounded-full bg-stone-100 dark:bg-zinc-800 overflow-hidden">
                                    <div className="h-full bg-gradient-to-r from-[#2B1820] via-rose-500 to-amber-400 transition-all" style={{ width: `${progress}%` }} />
                                </div>
                                <div className="text-[11px] text-stone-500 font-semibold">
                                    {progress < 100 ? `Subiendo a Google Drive... ${progress}%` : 'Verificando el archivo...'}
                                </div>
                            </div>
                        )}
                        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}

                        <div className="flex justify-end">
                            <button disabled={!file || !version.trim() || progress !== null} className="flex items-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-[#2B1820] via-[#4A2230] to-rose-700 hover:brightness-110 text-amber-100 text-xs font-bold disabled:opacity-45 cursor-pointer">
                                <Upload className="w-4 h-4" /> Publicar versión
                            </button>
                        </div>
                    </form>

                    {releases.length > 0 && (
                        <div className="bg-[#FFFDFB] dark:bg-[#141012] border border-stone-200/80 dark:border-zinc-800/90 rounded-3xl overflow-hidden shadow-sm">
                            <div className="px-6 py-4 font-serif-luxury text-base font-semibold text-stone-900 dark:text-white border-b border-stone-100 dark:border-zinc-800/80">Historial de versiones</div>
                            <div className="divide-y divide-stone-100 dark:divide-zinc-800/80">
                                {releases.map((r, i) => (
                                    <div key={r.id} className="px-6 py-3.5 flex items-center justify-between gap-3 text-xs">
                                        <div>
                                            <div className="font-bold text-stone-900 dark:text-white">
                                                {r.version} {i === 0 && <span className="ml-1.5 px-2 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 text-[10px] font-bold">ACTUAL</span>}
                                            </div>
                                            <div className="text-stone-500 dark:text-zinc-400">
                                                {formatDate(r.created_at)} · {formatSize(r.file_size)} · {r.downloads} {r.downloads === 1 ? 'descarga' : 'descargas'}
                                                {r.uploaded_by ? ` · ${r.uploaded_by}` : ''}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-1">
                                            <a href={r.download_url} title="Descargar" className="p-2 rounded-xl text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                                                <Download className="w-4 h-4" />
                                            </a>
                                            <button onClick={() => handleDelete(r)} title="Eliminar" className="p-2 rounded-xl text-zinc-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/30">
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
