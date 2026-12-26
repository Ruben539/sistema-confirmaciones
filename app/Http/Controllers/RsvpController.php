<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Guest;
use App\Services\EventMilestoneService;
use App\Services\GuestMessages;
use App\Services\OpenAiWhatsAppService;
use Illuminate\Http\Request;

class RsvpController extends Controller
{
    public function show($token)
    {
        $guest = Guest::with('event')->where('token', $token)->firstOrFail();
        $event = $guest->event;

        $isExpired = false;
        $deadlineDateFormatted = null;

        if ($event && ($deadlineDate = $event->rsvpDeadline())) {
            $deadlineDateFormatted = $deadlineDate->format('d/m/Y');
            $isExpired = now()->greaterThan($deadlineDate);

            if ($isExpired && $guest->status === 'pending' && ($event->auto_decline_expired ?? true)) {
                \App\Models\GuestActivity::withContext(['via' => 'deadline'], fn () => $guest->update([
                    'status' => 'declined',
                    'notes' => ($guest->notes ? $guest->notes . ' | ' : '') . "Cancelado automáticamente por fecha límite expirada ({$deadlineDateFormatted})",
                    'confirmed_adults' => 0,
                    'confirmed_youth' => 0,
                    'confirmed_children' => 0,
                    'confirmed_passes' => 0,
                ]));
            }
        }

        $dedications = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_dedications')) {
                $dedications = \App\Models\EventDedication::where('event_id', $event->id)
                    ->where('is_approved', true)
                    ->latest()
                    ->take(30)
                    ->get();
            }
        } catch (\Throwable $e) {
            $dedications = [];
        }

        $songRequests = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_song_requests')) {
                $songRequests = \App\Models\EventSongRequest::where('event_id', $event->id)
                    ->latest()
                    ->take(25)
                    ->get();
            }
        } catch (\Throwable $e) {
            $songRequests = [];
        }

        // Sin Invitación Digital en el plan: el invitado ve solo la página básica de confirmación
        if ($event && !$event->hasDigitalInvitation()) {
            $event->withoutDigitalInvitation();
            $dedications = [];
            $songRequests = [];
        }

        return response()->json([
            'guest' => $this->guestForRsvpPage($guest),
            'event' => $event?->toPublicArray(),
            'is_expired' => $isExpired,
            'deadline_date' => $deadlineDateFormatted,
            'dedications' => $dedications,
            'song_requests' => $songRequests,
        ]);
    }

    public function submit(Request $request, $token)
    {
        $guest = Guest::with('event')->where('token', $token)->firstOrFail();
        $event = $guest->event;

        if ($guest->status === 'attended') {
            return response()->json([
                'message' => 'Tu ingreso al evento ya fue registrado, por lo que no se puede modificar la confirmación.'
            ], 422);
        }

        if ($event && !$event->isActive()) {
            return response()->json([
                'message' => "{$event->inactiveReason()} Ya no se reciben confirmaciones para este evento."
            ], 422);
        }

        if ($event && ($deadlineDate = $event->rsvpDeadline())) {
            if (now()->greaterThan($deadlineDate)) {
                $formattedDeadline = $deadlineDate->format('d/m/Y');
                return response()->json([
                    'message' => "El plazo límite para confirmar asistencia a este evento venció el {$formattedDeadline}. Para cualquier modificación, por favor contactá a la organización."
                ], 422);
            }
        }

        $validated = $request->validate([
            'status' => 'required|in:confirmed,declined',
            'confirmed_passes' => 'nullable|integer|min:0',
            'confirmed_adults' => 'nullable|integer|min:0',
            'confirmed_youth' => 'nullable|integer|min:0',
            'confirmed_children' => 'nullable|integer|min:0',
            'dietary_restrictions' => 'nullable|string',
            'notes' => 'nullable|string',
            'song_suggestion' => 'nullable|string|max:255',
            'document_number' => 'nullable|string|max:40',
            'members' => 'nullable|array|max:19',
            'members.*.id' => 'nullable|integer',
            'members.*.name' => 'nullable|string|max:120',
            'members.*.document_number' => 'nullable|string|max:40',
        ]);

        $updateData = [
            'dietary_restrictions' => $validated['dietary_restrictions'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];

        if (array_key_exists('song_suggestion', $validated)) {
            $updateData['song_suggestion'] = $validated['song_suggestion'];
        }

        if ($validated['status'] === 'confirmed') {
            $maxPasses = max(1, (int) $guest->passes);
            $maxAdults = max(0, (int) $guest->adults);
            $maxYouth = max(0, (int) $guest->youth);
            $maxChildren = max(0, (int) $guest->children);
            $hasComposition = ($maxAdults + $maxYouth + $maxChildren) > 0;

            $confAdults = isset($validated['confirmed_adults']) ? (int) $validated['confirmed_adults'] : ($hasComposition ? $maxAdults : $maxPasses);
            $confYouth = isset($validated['confirmed_youth']) ? (int) $validated['confirmed_youth'] : $maxYouth;
            $confChildren = isset($validated['confirmed_children']) ? (int) $validated['confirmed_children'] : $maxChildren;

            if ($hasComposition) {
                $confAdults = min($confAdults, $maxAdults);
                $confYouth = min($confYouth, $maxYouth);
                $confChildren = min($confChildren, $maxChildren);
            }

            $sumPeople = $confAdults + $confYouth + $confChildren;
            $confPasses = isset($validated['confirmed_passes'])
                ? min((int) $validated['confirmed_passes'], $maxPasses)
                : min($sumPeople, $maxPasses);

            if ($sumPeople > $maxPasses) {
                $confAdults = min($confAdults, $maxPasses);
                $confYouth = min($confYouth, max(0, $maxPasses - $confAdults));
                $confChildren = min($confChildren, max(0, $maxPasses - $confAdults - $confYouth));
                $confPasses = $confAdults + $confYouth + $confChildren;
            }

            if ($confPasses < 1) {
                return response()->json([
                    'message' => 'Indicá al menos 1 asistente para confirmar.'
                ], 422);
            }

            $updateData['status'] = 'confirmed';
            $updateData['confirmed_adults'] = $confAdults;
            $updateData['confirmed_youth'] = $confYouth;
            $updateData['confirmed_children'] = $confChildren;
            $updateData['confirmed_passes'] = $confPasses;
        } else {
            $updateData['status'] = 'declined';
            $updateData['confirmed_adults'] = 0;
            $updateData['confirmed_youth'] = 0;
            $updateData['confirmed_children'] = 0;
            $updateData['confirmed_passes'] = 0;
        }

        // Data the event asks for when confirming (Configuración del Evento → datos a pedir al confirmar)
        $members = null;
        if ($validated['status'] === 'confirmed' && $event) {
            [$docError, $document, $members] = $this->rsvpRequiredData($event, $validated, $updateData);
            if ($docError) {
                return response()->json(['message' => $docError], 422);
            }
            if ($document !== null) {
                $updateData['document_number'] = $document;
            }
        }

        $updateData['conversation_state'] = 'completed';
        $updateData['pending_correction_from'] = null;

        $previousStatus = $guest->status;
        $previousPasses = (int) $guest->confirmed_passes;

        \Illuminate\Support\Facades\DB::transaction(function () use ($guest, $updateData, $members) {
            $guest->update($updateData);
            if ($members !== null) {
                $guest->saveMembers($members);
            }
        });

        if ($validated['status'] === 'confirmed') {
            EventMilestoneService::checkMilestone($guest->event_id);

            // Send the WhatsApp QR pass on initial confirmation (or if confirmed headcount changed),
            // avoiding duplicate QR messages when the guest just edits notes/dietary or resubmits.
            $shouldSendPass = $previousStatus !== 'confirmed'
                || $previousPasses !== (int) $updateData['confirmed_passes'];

            if ($shouldSendPass && !empty($guest->phone)) {
                $this->sendWhatsAppQrPass($guest);
            }
        }

        return response()->json([
            'message' => '¡Gracias! Ya recibimos tu respuesta 💛',
            'guest' => $this->guestForRsvpPage($guest),
        ]);
    }

    // The guest as the confirmation page sees it: with the named companions (to show / complete their data)
    private function guestForRsvpPage(Guest $guest): Guest
    {
        return $guest->fresh()->load(['members' => fn ($q) => $q->select('id', 'guest_id', 'name', 'document_number', 'category', 'position')]);
    }

    private const DOCUMENT_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z.\-\s]{2,39}$/u';

    /**
     * Validates the data the event asks for when the guest confirms (see Event::asksOnRsvp).
     * Returns [error message|null, holder's ID number|null, companions to save|null].
     * Companion categories follow the confirmed counts (the holder counts as the first adult, or the first
     * youth/child when no adult comes); children may leave their ID number blank.
     */
    private function rsvpRequiredData(Event $event, array $validated, array $updateData): array
    {
        $asksDocument = $event->asksOnRsvp('document');
        $asksCompanions = $event->asksOnRsvp('companions');
        $document = null;

        $rawDocument = trim(preg_replace('/\s+/u', ' ', (string) ($validated['document_number'] ?? '')));
        if ($rawDocument !== '') {
            if (!preg_match(self::DOCUMENT_PATTERN, $rawDocument)) {
                return ['Revisá tu número de cédula: solo números (y letras si es un documento extranjero).', null, null];
            }
            $document = $rawDocument;
        } elseif ($asksDocument) {
            return ['Ingresá tu número de cédula para confirmar.', null, null];
        }

        if (!$asksCompanions) {
            return [null, $document, null];
        }

        $categories = array_merge(
            array_fill(0, (int) $updateData['confirmed_adults'], 'adult'),
            array_fill(0, (int) $updateData['confirmed_youth'], 'youth'),
            array_fill(0, (int) $updateData['confirmed_children'], 'child'),
        );
        array_shift($categories); // the holder
        $needed = max(0, (int) $updateData['confirmed_passes'] - 1);
        $categories = array_slice(array_pad($categories, $needed, 'adult'), 0, $needed);

        $sent = array_values($validated['members'] ?? []);
        $members = [];
        foreach ($categories as $i => $category) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($sent[$i]['name'] ?? '')));
            $memberDoc = trim(preg_replace('/\s+/u', ' ', (string) ($sent[$i]['document_number'] ?? '')));
            $n = $i + 1;
            if ($name === '') {
                return ["Completá el nombre del acompañante {$n}.", null, null];
            }
            if ($memberDoc !== '' && !preg_match(self::DOCUMENT_PATTERN, $memberDoc)) {
                return ["Revisá la cédula del acompañante {$n} ({$name}).", null, null];
            }
            if ($memberDoc === '' && $asksDocument && $category !== 'child') {
                return ["Ingresá la cédula del acompañante {$n} ({$name}).", null, null];
            }
            $members[] = [
                'id' => $sent[$i]['id'] ?? null,
                'name' => mb_substr($name, 0, 120),
                'document_number' => $memberDoc,
                'category' => $category,
            ];
        }

        return [null, $document, $members];
    }

    private function sendWhatsAppQrPass(Guest $guest)
    {
        // Automatic WhatsApp off or event finished/inactive: never send a pass
        if (!\App\Services\WhatsAppGateway::automationEnabled()) {
            return ;
        }
        $event = $guest->event;
        if (!$event || !$event->isActive()) {
            return ;
        }
        try {
            $qrUrl = "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=" . urlencode($guest->token);
            $message = GuestMessages::passMessage($guest, $event, false);

            $result = \App\Services\WhatsAppGateway::sendPass($guest, $message, $qrUrl, \App\Services\WhatsAppThrottle::sessionForEvent($event));
            if ($result['ok']) {
                \App\Models\GuestMessage::logOutgoing($guest, $message . "\n[Pase QR adjunto]");
            }
            \App\Models\GuestActivity::record($guest, $result['ok'] ? 'qr_sent' : 'qr_failed', $result['ok'] ? 'Pase QR enviado por WhatsApp' : 'No se pudo enviar el pase QR por WhatsApp');
        } catch (\Throwable $e) {
            \App\Models\GuestActivity::record($guest, 'qr_failed', 'No se pudo enviar el pase QR por WhatsApp');
            \Illuminate\Support\Facades\Log::warning("[RsvpController] No se pudo enviar WhatsApp con QR al confirmar desde el formulario web: " . $e->getMessage());
        }
    }

    public function uploadDedication(Request $request, $token)
    {
        $guest = Guest::with('event')->where('token', $token)->firstOrFail();
        $event = $guest->event;

        $validated = $request->validate([
            'message' => 'nullable|string|max:1000',
            'type' => 'required|in:photo,video,text',
            'media' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm,quicktime|max:40960',
        ]);

        $mediaPath = null;
        if ($request->hasFile('media')) {
            $file = $request->file('media');
            if (\App\Services\GoogleDriveService::isConfigured()) {
                $drive = new \App\Services\GoogleDriveService();
                $ext = $file->getClientOriginalExtension() ?: 'jpg';
                $driveResult = $drive->uploadEventFile($event, $file, 'dedicatoria_' . $event->id . '_' . time() . '.' . $ext);
                if ($driveResult && !empty($driveResult['direct_url'])) {
                    $mediaPath = $driveResult['direct_url'];
                }
            }

            if (!$mediaPath) {
                $mediaPath = $file->store('dedications', 'public');
            }
        }

        $dedication = \App\Models\EventDedication::create([
            'event_id' => $event->id,
            'guest_id' => $guest->id,
            'author_name' => $guest->name,
            'type' => $validated['type'],
            'media_path' => $mediaPath,
            'message' => $validated['message'] ?? null,
            'is_approved' => !$event->dedications_require_approval,
        ]);

        return $this->dedicationCreatedResponse($dedication);
    }

    public function uploadPublicDedication(Request $request, $code)
    {
        $event = \App\Models\Event::findByPublicCodeOrFail($code);

        $validated = $request->validate([
            'author_name' => 'required|string|max:120',
            'message' => 'nullable|string|max:1000',
            'type' => 'required|in:photo,video,text',
            'media' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm,quicktime|max:40960',
        ]);

        $mediaPath = null;
        if ($request->hasFile('media')) {
            $file = $request->file('media');
            if (\App\Services\GoogleDriveService::isConfigured()) {
                $drive = new \App\Services\GoogleDriveService();
                $ext = $file->getClientOriginalExtension() ?: 'jpg';
                $driveResult = $drive->uploadEventFile($event, $file, 'dedicatoria_publica_' . $event->id . '_' . time() . '.' . $ext);
                if ($driveResult && !empty($driveResult['direct_url'])) {
                    $mediaPath = $driveResult['direct_url'];
                }
            }

            if (!$mediaPath) {
                $mediaPath = $file->store('dedications', 'public');
            }
        }

        $dedication = \App\Models\EventDedication::create([
            'event_id' => $event->id,
            'guest_id' => null,
            'author_name' => $validated['author_name'],
            'type' => $validated['type'],
            'media_path' => $mediaPath,
            'message' => $validated['message'] ?? null,
            'is_approved' => !$event->dedications_require_approval,
        ]);

        return $this->dedicationCreatedResponse($dedication);
    }

    private function dedicationCreatedResponse(\App\Models\EventDedication $dedication)
    {
        $pending = !$dedication->is_approved;

        return response()->json([
            'message' => $pending
                ? '¡Gracias! Tu dedicatoria se mostrará en la pantalla cuando el equipo del evento la apruebe.'
                : '¡Dedicatoria publicada con éxito!',
            'pending_approval' => $pending,
            'dedication' => $dedication,
        ]);
    }

    public function publicInvitation($code)
    {
        $event = \App\Models\Event::findByPublicCodeOrFail($code);

        $dedications = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_dedications')) {
                $dedications = \App\Models\EventDedication::where('event_id', $event->id)
                    ->where('is_approved', true)
                    ->latest()
                    ->take(30)
                    ->get();
            }
        } catch (\Throwable $e) {
            $dedications = [];
        }

        $songRequests = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_song_requests')) {
                $songRequests = \App\Models\EventSongRequest::where('event_id', $event->id)
                    ->latest()
                    ->take(25)
                    ->get();
            }
        } catch (\Throwable $e) {
            $songRequests = [];
        }

        return response()->json([
            'event' => $event->toPublicArray(),
            'dedications' => $dedications,
            'song_requests' => $songRequests,
        ]);
    }

    public function suggestDedication(Request $request)
    {
        $guestName = $request->input('guest_name', 'Un invitado');
        $coupleNames = $request->input('couple_names', 'los anfitriones');
        $eventType = $request->input('event_type', 'evento');
        $tone = $request->input('tone', 'cariñoso');

        $gemini = new \App\Services\GoogleGeminiService();
        $suggestion = $gemini->suggestDedication($guestName, $coupleNames, $eventType, $tone);

        if (!$suggestion) {
            return response()->json([
                'message' => 'No se pudo generar la dedicatoria con IA en este momento.'
            ], 500);
        }

        return response()->json([
            'suggestion' => $suggestion
        ]);
    }

    public function handleIncomingWhatsApp(Request $request)
    {
        // Optional: only enforced if WHATSAPP_WEBHOOK_SECRET is set (on Laravel and on the bot)
        $secret = config('whatsapp.webhook_secret');
        if ($secret && !hash_equals($secret, (string) $request->header('X-Webhook-Secret'))) {
            return response()->json(['processed' => false, 'reason' => 'Unauthorized'], 401);
        }
        \App\Models\GuestActivity::setSource('whatsapp');

        $rawDigits = preg_replace('/[^\d]/', '', $request->input('phone', ''));
        $message = $this->normalizeIncomingText((string) $request->input('message', ''));
        $mediaType = mb_strtolower(trim((string) $request->input('media_type', '')));

        if (empty($rawDigits) || ($message === '' && $mediaType === '')) {
            return response()->json(['processed' => false, 'reason' => 'Empty phone or message']);
        }

        // 0. Administrator Chatbot Commands (e.g. "APROBAR 1" or "RECHAZAR 1")
        // Only from an administrator's phone: otherwise any guest could approve requests by texting the bot
        if (\App\Services\WhatsAppGateway::automationEnabled() && preg_match('/^(aprobar|autorizar|rechazar)\s+(\d+)$/i', $message, $matches) && $this->isAdminPhone($rawDigits)) {
            $action = strtolower($matches[1]);
            $reqId = (int)$matches[2];
            $planReq = \App\Models\PlanRequest::with(['event', 'planner'])->find($reqId);

            if ($planReq) {
                if (in_array($action, ['aprobar', 'autorizar'])) {
                    $planReq->applyToEvent();
                    $planReq->update([
                        'status' => 'approved',
                        'admin_notes' => 'Aprobado vía WhatsApp Bot',
                        'reviewed_at' => now(),
                    ]);

                    $eventTitle = $planReq->event->couple_names ?? $planReq->event->title;
                    $reply = $planReq->isDigitalInvitation()
                        ? "✅ *SOLICITUD #{$reqId} APROBADA EXITOSAMENTE*\n\nEl evento '{$eventTitle}' ya tiene la *Invitación Digital* habilitada.\nLa Wedding Planner ya puede configurarla desde el panel."
                        : "✅ *SOLICITUD #{$reqId} APROBADA EXITOSAMENTE*\n\nEl evento '{$eventTitle}' ahora cuenta con el *" . (\App\Models\Event::PLANS[$planReq->requested_plan]["label"] ?? $planReq->requested_plan) . "* y una capacidad de *{$planReq->requested_guests} invitados máx*.\nLa Wedding Planner ya puede continuar cargando su lista.";

                    return response()->json([
                        'processed' => true,
                        'reason' => 'Admin plan request approved via WhatsApp',
                        'reply' => $reply
                    ]);
                } else if ($action === 'rechazar') {
                    $planReq->update([
                        'status' => 'rejected',
                        'admin_notes' => 'Rechazado vía WhatsApp Bot',
                        'reviewed_at' => now(),
                    ]);

                    return response()->json([
                        'processed' => true,
                        'reason' => 'Admin plan request rejected via WhatsApp',
                        'reply' => "❌ La solicitud #{$reqId} (" . $planReq->summary() . ") ha sido rechazada."
                    ]);
                }
            }
        }

        // El bot avisa con is_lid cuando WhatsApp envió el contacto como @lid sin su número real:
        // en ese caso "phone" es el LID y se resuelve con la relación LID -> invitado guardada.
        if ($request->boolean('is_lid')) {
            $guest = Guest::with('event')
                ->where('whatsapp_lid', $rawDigits)
                ->orderBy('created_at', 'desc')
                ->first();

            if (!$guest) {
                $resolved = $this->linkGuestByWhatsappLid($rawDigits, $message);
                if ($resolved instanceof \Illuminate\Http\JsonResponse) {
                    // Automation off: nobody answers automatically (not even to ask for the number)
                    return \App\Services\WhatsAppGateway::automationEnabled()
                        ? $resolved
                        : response()->json(['processed' => false, 'reason' => 'WhatsApp automation disabled']);
                }
                $guest = $resolved;

                // Retomar el mensaje original que llegó antes de identificar al invitado (ej: "1")
                $pending = \Illuminate\Support\Facades\Cache::pull("wa_lid_pending:{$rawDigits}");
                if (empty($pending) && !\App\Services\WhatsAppGateway::automationEnabled()) {
                    $pending = $message; // just save it (below), without the automatic greeting
                }
                if (empty($pending)) {
                    $external = (bool) $guest->event?->usesExternalInvitation();
                    $menu = $external ? "\n\n" . \App\Services\ExternalInvitation::details($guest) : (($guest->conversation_state ?? 'awaiting_attendance') === 'awaiting_attendance' && !$guest->event?->confirmsElsewhere()
                        ? "\n\n¿Vas a poder acompañarnos? Respondé con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder"
                        : "");
                    return response()->json([
                        'processed' => true,
                        'reason' => 'WhatsApp LID linked to guest',
                        'reply' => "¡Gracias, {$guest->name}! 🤖 Ya encontré tu invitación.{$menu}\n\n🤖 _Asistente automático de confirmaciones._"
                    ]);
                }
                $message = trim($pending);
            }
        } else {
            $guest = $this->findGuestByPhone($rawDigits);
        }

        if (!$guest) {
            \Illuminate\Support\Facades\Log::warning("[RSVP WhatsApp] Invitado no encontrado para teléfono entrante: {$rawDigits}");
            return response()->json(['processed' => false, 'reason' => 'Guest not found']);
        }

        // Which bot (WhatsApp number) the guest writes to: the panel answers them through the same one
        \App\Services\WhatsAppGateway::rememberBotSession($guest, (string) $request->input('session', ''), $rawDigits);

        // Transcribe Baileys voice notes with OpenAI Whisper (only for known guests of active events)
        $displayMessage = trim((string) $request->input('display_message', ''));
        $audioBase64 = (string) $request->input('audio_base64', '');
        if ($audioBase64 !== '' && OpenAiWhatsAppService::audioTranscriptionEnabled() && (!$guest->event || $guest->event->isActive())) {
            $binary = base64_decode($audioBase64, true);
            if ($binary !== false && strlen($binary) > 0 && strlen($binary) <= 5 * 1024 * 1024) {
                $audioMime = (string) $request->input('audio_mime', 'audio/ogg');
                $transcript = (new OpenAiWhatsAppService())->transcribeAudio($binary, 'voice.ogg', $audioMime);
                if ($transcript !== null && $transcript !== '') {
                    $cleanTranscript = $this->normalizeIncomingText($transcript);
                    if ($cleanTranscript !== '') {
                        $displayMessage = $message !== ''
                            ? "{$message}\n[Audio] {$cleanTranscript}"
                            : "[Audio] {$cleanTranscript}";
                        $message = $message !== ''
                            ? "{$message}\n{$cleanTranscript}"
                            : $cleanTranscript;
                    }
                }
            }
        }

        $storedIncoming = $displayMessage !== ''
            ? $displayMessage
            : ($message !== '' ? $message : '[' . ucfirst($mediaType) . ' recibido sin texto]');

        \Illuminate\Support\Facades\Log::info("[RSVP WhatsApp] Mensaje entrante de {$guest->name} ({$rawDigits}): '{$storedIncoming}'");

        // Serialize per-guest processing so rapid webhooks never race or send duplicate QR passes
        $processGuest = function () use ($guest, $request, $message, $mediaType, $storedIncoming) {
            $guest->refresh();
            $guest->load('event');

            // The conversation is kept per guest (guest_messages) and shown to the planner in "Mensajes" of
            // the panel: everything goes through one WhatsApp number, so that is where a person reads and answers
            $this->needsPerson = false;
            $this->aiNote = null;
            $this->detectPersonChatting($guest);
            // Automation off: nothing answers automatically; the message is saved for the panel's "WhatsApp" module
            $isDigitalInvitation = (bool) $guest->event?->hasDigitalInvitation();
            $isCloudViewInvitationButton = $isDigitalInvitation
                && $request->input('channel') === 'cloud'
                && preg_match('/^ver (la |mi )?invitaci[oó]n$/u', mb_strtolower(trim($message)));

            if (!\App\Services\WhatsAppGateway::automationEnabled()) {
                $response = response()->json(['processed' => false, 'reason' => 'WhatsApp automation disabled']);
                $this->needsPerson = true;
            } elseif ($isCloudViewInvitationButton) {
                $media = null;
                if (!empty($guest->event->cover_photo_path)) {
                    $disk = \Illuminate\Support\Facades\Storage::disk('public');
                    $media = $disk->exists($guest->event->cover_photo_path) ? $disk->path($guest->event->cover_photo_path) : $guest->event->cover_photo_url;
                }
                $response = response()->json(array_filter([
                    'processed' => true,
                    'reason' => 'Digital invitation link delivered via Cloud button',
                    'reply' => \App\Services\WhatsAppMessage::build($guest, 'invitation'),
                    'media_url' => $media,
                ]));
            } elseif ($isDigitalInvitation) {
                // Digital invitation events confirm on the web page: the bot never interacts with the guest on WhatsApp
                $response = response()->json(['processed' => false, 'reason' => 'Digital invitation event: bot disabled']);
                $this->needsPerson = true;
            } elseif ($guest->event?->usesExternalInvitation()) {
                // Digital invitation made elsewhere: the bot reminds its link and takes the data the event asks for
                $response = $this->replyExternalInvitation($guest, $guest->event, $message);
            } elseif ($guest->event?->botOnlyTakesDocument()) {
                // Confirmation happens elsewhere (e.g. an external invitation link): the bot only takes the ID number
                $response = $this->replyDocumentOnly($guest, $guest->event, $message);
            } elseif ($message === '' && $mediaType !== '') {
                $response = $this->replyToMediaOnly($guest, $guest->event, $mediaType);
            } else {
                $stateBefore = $guest->status === 'pending' ? 'awaiting_attendance' : ($guest->conversation_state ?? 'awaiting_attendance');
                $response = $this->replyToGuest($guest, $message);
                $this->closeDroppedMenuStep($guest, $response);
                $response = $this->askDocumentIfNeeded($guest, $stateBefore, $response);
                $response = $this->leaveToPersonIfChatting($message, $response);
            }
            $data = $response->getData(true);
            $botReply = $data['reply'] ?? null;
            if ($botReply && !$isDigitalInvitation) {
                $includeContact = $this->needsPerson || ($guest->fresh()->conversation_state === 'completed');
                $botReply = GuestMessages::withBotSignature($botReply, $guest->event, $includeContact);
                $data['reply'] = $botReply;
                $response->setData($data);
            }

            // Long messages (or short operational notes detected by AI) are kept in the guest's notes
            $isLong = mb_strlen($message) >= self::LONG_MESSAGE_CHARS;
            $guest->refresh();
            $updates = [
                // The number the guest writes to is the one that answers from now on
                'whatsapp_channel' => $request->input('channel') === 'cloud' ? 'cloud' : 'baileys',
                'last_message_at' => now(),
                'unread_messages' => (int) $guest->unread_messages + 1,
                'needs_reply' => $guest->needs_reply || $isLong || $this->needsPerson,
            ];
            if ($isLong) {
                $note = '[WhatsApp ' . now()->format('d/m H:i') . '] ' . mb_substr($storedIncoming, 0, 1000);
                $updates['notes'] = $guest->notes ? $guest->notes . "\n" . $note : $note;
            } elseif ($this->aiNote) {
                $note = '[WhatsApp ' . now()->format('d/m H:i') . '] ' . mb_substr($this->aiNote, 0, 255);
                $updates['notes'] = $guest->notes ? $guest->notes . "\n" . $note : $note;
            }
            $guest->update($updates);

            \App\Models\GuestMessage::create([
                'event_id' => $guest->event_id,
                'guest_id' => $guest->id,
                'direction' => 'in',
                'author' => 'guest',
                'body' => mb_substr($storedIncoming, 0, 4000),
            ]);
            if ($botReply) {
                \App\Models\GuestMessage::create([
                    'event_id' => $guest->event_id,
                    'guest_id' => $guest->id,
                    'direction' => 'out',
                    'author' => 'bot',
                    'body' => mb_substr($botReply, 0, 4000),
                ]);
            }

            return $response;
        };

        try {
            return \Illuminate\Support\Facades\Cache::lock("wa:guest_lock:{$guest->id}", 20)->block(12, $processGuest);
        } catch (\Throwable $e) {
            return $processGuest();
        }
    }

    // Clear "we can't go" phrases
    private const STRONG_DECLINE_PATTERN = '/(no (voy|vamos) a (poder|ir|asistir|estar)|no (podre|podré|podremos|podria|podría|podriamos|podríamos) (ir|asistir|estar|acompa)|no poder (asistir|ir|estar|acompa)|no podemos (ir|asistir|estar)|(me|nos) es imposible|imposible (asistir|ir)|lamentablemente no|no (asistiremos|iremos|ire|iré)\b)/iu';

    /**
     * The bot just finished the confirmation (state went to 'completed' with the guest confirmed): if the
     * event asks for the ID number by WhatsApp and the guest has none, the chat goes on to ask for it.
     */
    private function askDocumentIfNeeded(Guest $guest, string $stateBefore, \Illuminate\Http\JsonResponse $response): \Illuminate\Http\JsonResponse
    {
        $guest->refresh();
        $data = $response->getData(true);
        if (empty($data['reply'])
            || in_array($stateBefore, ['completed', 'awaiting_document'], true) // already asked in this chat
            || $guest->conversation_state !== 'completed'
            || $guest->status !== 'confirmed'
            || trim((string) $guest->document_number) !== ''
            || !$guest->event?->asksOnRsvp('bot_document')) {
            return $response;
        }

        $guest->update(['conversation_state' => 'awaiting_document']);
        \Illuminate\Support\Facades\Cache::forget("document_ask:{$guest->id}");

        $data['reply'] = GuestMessages::withoutChatEndNote($data['reply']) . "\n\n" . GuestMessages::documentQuestion();
        $data['conversation_state'] = 'awaiting_document';
        unset($data['guest']);
        $response->setData($data);

        return $response;
    }

    // The guest was being asked the menu when the option was turned off (Event::botAsksDietary): it isn't asked again
    private static function menuStepDropped(Guest $guest): bool
    {
        return $guest->status !== 'pending' && $guest->conversation_state === 'awaiting_dietary'
            && $guest->event && !$guest->event->botAsksDietary();
    }

    // That step ends with the next thing the bot answers, so askDocumentIfNeeded can go on to the ID number. If nothing
    // is sent (an emoji, a person chatting) it stays as it was: the ID number would be left without asking.
    private function closeDroppedMenuStep(Guest $guest, \Illuminate\Http\JsonResponse $response): void
    {
        $guest->refresh();
        if (!$this->personChatting && self::menuStepDropped($guest) && !empty($response->getData(true)['reply'])) {
            $guest->update(['conversation_state' => 'completed']);
        }
    }

    // The menu the guest answers late, to the question made before the option was turned off; null = something else
    private function lateMenuAnswer(string $message, string $msgClean): ?string
    {
        if (preg_match(self::NO_DIET_PATTERN, $msgClean)) {
            return $this->answersThePerson($msgClean, 'awaiting_dietary') ? null : 'Sin restricciones';
        }
        $isMenu = preg_match(self::FOOD_PATTERN, $msgClean) && !self::isQuestion($msgClean) && !str_contains($message, '?')
            && !preg_match(self::STRONG_DECLINE_PATTERN, $msgClean) && mb_strlen($message) < self::LONG_MESSAGE_CHARS;

        return $isMenu ? trim($message) : null;
    }

    private function saveLateMenu(Guest $guest, Event $event, string $diet): \Illuminate\Http\JsonResponse
    {
        $guest->update(['dietary_restrictions' => $diet, 'conversation_state' => 'completed']);

        return response()->json([
            'processed' => true,
            'reason' => 'Menu answered after the option was turned off',
            'status' => $guest->status,
            'conversation_state' => 'completed',
            'guest' => $guest,
            'reply' => GuestMessages::menuSaved($guest, $event, $diet === 'Sin restricciones' ? null : $diet),
            'media_url' => 'https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=' . urlencode($guest->token),
        ]);
    }

    /**
     * Event that doesn't ask the menu: whatever OpenAI decided, its text goes out without that question.
     * null = nothing else was said: the fixed rules answer.
     */
    private function withoutAiMenuQuestion(?Event $event, \Illuminate\Http\JsonResponse $response): ?\Illuminate\Http\JsonResponse
    {
        $data = $response->getData(true);
        if (!$event || $event->botAsksDietary() || empty($data['reply']) || !GuestMessages::asksMenu($data['reply'])) {
            return $response;
        }
        $data['reply'] = GuestMessages::withoutMenuQuestion($data['reply']);
        if ($data['reply'] === '') {
            if (!isset($data['status'])) {
                return null;
            }
            unset($data['reply']); // the answer was already saved: the rules must not process it again
        }
        $response->setData($data);

        return $response;
    }

    // ID number in a WhatsApp message: "1234567", "1.234.567", "CI 1234567" (5 to 8 digits; never a phone number)
    public static function documentFromText(string $text): ?string
    {
        // "0981 123456" is one number (a phone), and so is "1 234 567"
        $text = preg_replace('/(?<=\d)[\s\-]+(?=\d)/u', '', $text);
        if (preg_match('/(?<![\d.])(\d{1,2}(?:\.\d{3}){2}|\d{3}\.\d{3}|\d{5,8})(?![\d.])/u', $text, $m)) {
            return str_replace('.', '', $m[1]);
        }
        return null;
    }

    // Every word left in the message is part of the guest's name ("Amira Sardi" for "Amira Sardi Benítez")
    private static function isOwnName(Guest $guest, string $text): bool
    {
        $words = fn (string $t) => array_values(array_filter(
            preg_split('/[^a-z]+/', mb_strtolower(\Illuminate\Support\Str::ascii($t))),
            fn ($w) => strlen($w) >= 2
        ));
        $said = $words($text);
        $name = $words((string) $guest->name);

        return $said !== [] && $name !== [] && array_diff($said, $name) === [];
    }

    // The message without the ID number and the words around it ("hola, mi cédula es 1.234.567, gracias" -> "")
    private static function withoutDocument(string $text): string
    {
        $text = preg_replace('/(?<=\d)[\s\-]+(?=\d)/u', '', $text);
        $text = preg_replace('/(?<![\d.])(\d{1,2}(?:\.\d{3}){2}|\d{3}\.\d{3}|\d{5,8})(?![\d.])/u', ' ', $text);
        $fillers = '(hola|buenas|buen d[ií]a|buenas (tardes|noches)|gracias|muchas|saludos|mi|el|la|es|nro|n[uú]mero|n[°º]|de|c[eé]dula|c\.?\s?i|documento|identidad|ac[aá]|aqu[ií]|ah[ií]|va|te|les|paso|mando|env[ií]o)';
        $text = preg_replace('/(?<![\p{L}])' . $fillers . '(?![\p{L}])/iu', ' ', $text);
        return trim(preg_replace('/[\s.,:;!¡?¿\-]+/u', ' ', $text));
    }

    /**
     * Event where the bot only takes the guest's ID number (rsvp_fields.bot_document_only): it never asks or
     * records attendance and only talks about the ID number. Any 5-8 digit number is taken (the guest was
     * asked for it, e.g. "Ana Gómez 1234567"). Once the guest has an ID number (sent here or loaded from the
     * Excel / panel) the automatic chat is over: nothing else is answered or changed, it all goes to the panel.
     */
    private function replyDocumentOnly(Guest $guest, Event $event, string $message): \Illuminate\Http\JsonResponse
    {
        $this->needsPerson = true;

        if (!$event->isActive()) {
            return response()->json(['processed' => false, 'reason' => 'Event is not active']);
        }
        if (trim((string) $guest->document_number) !== '') {
            return response()->json(['processed' => false, 'reason' => 'Document-only bot: ID number already registered, chat finished']);
        }

        $document = self::documentFromText($message);
        if ($document !== null) {
            $guest->update(['document_number' => $document]);
            $this->needsPerson = false;
            return response()->json(array_filter([
                'processed' => true,
                'reason' => 'Document number saved (document-only bot)',
                'reply' => $this->personChatting
                    ? GuestMessages::documentReceived($guest, $document, 'completed')
                    : GuestMessages::documentOnlySaved($guest, $event, $document),
            ]));
        }

        if ($this->personChatting || !\Illuminate\Support\Facades\Cache::add("doc_only_notice:{$guest->id}", true, now()->addDay())) {
            return response()->json(['processed' => false, 'reason' => 'Document-only bot: left to the panel']);
        }

        return response()->json([
            'processed' => false,
            'reason' => 'Document-only bot: asked for the number',
            'reply' => GuestMessages::documentOnlyNotice($guest, $event),
        ]);
    }

    // What a guest says about food ("soy celíaco", "no como carne"): nothing else is saved as the menu
    private const FOOD_PATTERN = '/cel[ií]ac|vegetar|vegan|lactosa|l[aá]cteo|gluten|al[eé]rgi|diab[eé]t|hipertens|kosher|\bno (?:como|puedo comer|comemos)\b|\bsin (?:sal|az[uú]car|tacc|harinas?|carne)\b|\b(?:mariscos?|pescado|cerdo|chancho|man[ií]|nuez|nueces|frutos secos)\b/iu';
    private const NO_DIET_PATTERN = '/^(?:hola|buenas)?[\s,.!]*(?:no[\s,.]*)?(?:(?:no )?ten(?:go|emos) )?(?:ningun[ao]?|ning[uú]n|nada|no|sin restricci[oó]n(?:es)?|restricci[oó]n(?:es)?|normal|como de todo|comemos de todo|est[aá]ndar)(?: restricci[oó]n(?:es)?)?(?: alimentarias?)?[\s,.!]*(?:gracias)?[\s.!]*$/iu';

    /**
     * Event with a digital invitation made elsewhere (events.external_invitation_url): every detail is on that
     * link. The bot takes the data the event asks for (ID number, dietary restrictions: see
     * ExternalInvitation::missing), one at a time, and answers everything else with the link. "1" / "2" (or
     * a clear yes / no) sets the attendance and giving any of the data confirms too, so nobody who answered stays
     * as pending. The same answer isn't repeated over and over: then it's left to the panel.
     */
    private function replyExternalInvitation(Guest $guest, Event $event, string $message): \Illuminate\Http\JsonResponse
    {
        $External = \App\Services\ExternalInvitation::class;
        $silent = function (string $reason, bool $person = true) {
            $this->needsPerson = $person;
            return response()->json(['processed' => false, 'reason' => "External invitation: {$reason}"]);
        };
        $answer = function (string $reason, string $reply, bool $person, bool $confirmed = false) use ($guest) {
            $this->needsPerson = $person;
            return response()->json(['processed' => true, 'reason' => "External invitation: {$reason}", 'reply' => $reply] + ($confirmed ? [
                'status' => 'confirmed',
                'media_url' => 'https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=' . urlencode($guest->token),
            ] : []));
        };
        $firstToday = fn (string $what) => \Illuminate\Support\Facades\Cache::add("external_{$what}:{$guest->id}", true, now()->addDay());

        if (!$event->isActive()) {
            return $silent('event is not active');
        }

        $msgClean = mb_strtolower(trim($message));
        // "No voy a poder comer mariscos" is about food
        $saysNo = !preg_match(self::FOOD_PATTERN, $msgClean) && (preg_match(self::STRONG_DECLINE_PATTERN, $msgClean)
            || preg_match('/^no (?:voy|vamos|puedo|podemos|asisto|podr[eé])[\s.,!]*(?:gracias)?[\s.!]*$/u', $msgClean)
            // Only as an answer to "1 / 2": from someone confirmed, "2" may be two people and "no" something else
            || ($guest->status === 'pending' && $event->botAsksAttendance() && preg_match('/^(?:2|2️⃣|no)[\s.,!]*(?:gracias)?[\s.!]*$/u', $msgClean)));
        // "Mi cédula es 1234567 pero no voy a poder ir" / "todavía no sé si voy" saves the data and nothing else
        $canConfirm = $guest->status === 'pending' && !$saysNo && !$this->isUncertainAttendance($msgClean);
        $missing = $External::missing($guest);
        $asked = self::isQuestion($msgClean)
            || preg_match('/\b(?:hora|horario|direcci[oó]n|ubicaci[oó]n|d[oó]nde|lugar|vestimenta|dress|estacionamiento|invitaci[oó]n|link|enlace|p[aá]gina|regalos?)\b/iu', $msgClean);

        // 1. Data the event asks for
        // "1" and the ID number together ("1 1234567"): the option isn't part of the number
        $message = preg_replace('/^\s*1(?:\x{FE0F}?\x{20E3})?(?:\s|[,:)\-–])+(?=(?:\d{5,8}|\d{1,2}\.\d{3}\.\d{3})(?!\d))/u', '', $message);
        $document = $event->asksOnRsvp('bot_document') ? self::documentFromText($message) : null;
        if ($document !== null && !in_array('document', $missing, true)) {
            // Another number after giving it: a person decides (it may be a correction or somebody else's)
            return $document === (string) $guest->document_number ? $silent('same ID number', false) : $silent('another ID number');
        }
        // Said in their own words: OpenAI understands it, knowing what the event uses (link, 1 / 2, data). Options, plain
        // answers and ID numbers are handled below without it, and so is everything if it isn't available
        if ($document === null && $message !== '' && OpenAiWhatsAppService::isEnabled() && self::documentFromText($message) === null
            && !preg_match('/^(?:[12]|[12]️⃣|no)[\s.,!]*(?:gracias)?[\s.!]*$/u', $msgClean) && !self::isPlainYes($msgClean)
            && !($missing === [] && $this->isCourtesyOrEmojiOnly($message))
            && !($missing !== [] && $missing[0] === 'dietary' && preg_match(self::NO_DIET_PATTERN, $msgClean))) {
            if ($response = $this->replyExternalWithAi($guest, $event, $message, $missing, $answer)) {
                return $response;
            }
        }
        $diet = null;
        if (in_array('dietary', $missing, true) && !str_contains($message, '?')) {
            if (preg_match(self::FOOD_PATTERN, $msgClean) && mb_strlen($message) < self::LONG_MESSAGE_CHARS) {
                $diet = trim($document !== null ? preg_replace('/^y\s+/iu', '', trim(self::withoutDocument($message))) : $message);
            } elseif (!$saysNo && $missing[0] === 'dietary' && preg_match(self::NO_DIET_PATTERN, $msgClean) && !$this->answersThePerson($msgClean, 'awaiting_dietary')) {
                $diet = 'Sin restricciones'; // "No" only means this when it is what was asked
            }
        }
        if ($document !== null || $diet !== null) {
            $guest->update(array_filter(['document_number' => $document, 'dietary_restrictions' => $diet], fn ($v) => $v !== null));
            if ($canConfirm) {
                $this->confirmWholeInvitation($guest);
            } elseif ($saysNo && in_array($guest->status, ['pending', 'confirmed'], true)) {
                $guest->update([
                    'status' => 'declined', 'conversation_state' => 'completed',
                    'confirmed_adults' => 0, 'confirmed_youth' => 0, 'confirmed_children' => 0, 'confirmed_passes' => 0,
                ]);
                return $answer('data saved, declined', $External::notComing($guest), false);
            }
            return $answer('data saved', $External::saved($guest, $document, $diet, (bool) $asked, $canConfirm), str_contains($message, '?') || $saysNo || $guest->status === 'declined', $canConfirm);
        }

        // 2. Attendance. "Sí" / "no" right after a person wrote from the panel answer that person
        if ($guest->status !== 'attended' && !$asked && !$this->answersThePerson($msgClean, 'awaiting_attendance')) {
            if ($saysNo) {
                if ($guest->status === 'declined') {
                    return $silent('already declined', false);
                }
                $guest->update([
                    'status' => 'declined', 'conversation_state' => 'completed',
                    'confirmed_adults' => 0, 'confirmed_youth' => 0, 'confirmed_children' => 0, 'confirmed_passes' => 0,
                ]);
                return $answer('declined', $External::notComing($guest), false);
            }
            $places = max(1, (int) $guest->passes);
            $people = $this->headcountFrom($msgClean, $places, false);
            $saysYes = in_array($msgClean, ['1', '1️⃣'], true) || self::isPlainYes($msgClean) || $people !== null
                || preg_match('/\b(?:confirm(?:o|amos|ad[oa]s?)|asist(?:o|imos|ir[eé]|iremos))\b/iu', $msgClean);
            if ($saysYes && in_array($guest->status, ['pending', 'declined'], true) && !$this->isUncertainAttendance($msgClean)) {
                $this->confirmWholeInvitation($guest);
                if ($people !== null && $people <= $places) {
                    $this->applyHeadcount($guest, $people); // "Vamos 3"
                }
                // More people than invited: a person decides
                return $answer('confirmed', $External::confirmed($guest), $people !== null && $people > $places, true);
            }
        }

        // 3. Everything else: to the person writing from the panel, if there is one
        if ($this->personChatting) {
            return $this->leftToPerson();
        }
        if ($asked) {
            $key = "external_question:{$guest->id}";
            \Illuminate\Support\Facades\Cache::add($key, 0, now()->addHour());
            return match (\Illuminate\Support\Facades\Cache::increment($key)) {
                1 => $answer('question', $External::details($guest), true),
                2 => $answer('question forwarded', $External::forwarded($guest), true),
                default => $silent('more questions'),
            };
        }
        if ($msgClean === '1' || self::isPlainYes($msgClean) || preg_match('/\b(?:confirm\p{L}*|asist\p{L}*|voy|vamos|iremos|estaremos)\b/iu', $msgClean)) {
            return $firstToday('yes') ? $answer('attendance', $External::attendance($guest), false) : $silent('attendance, already answered');
        }
        if ($message !== '' && $missing === [] && $this->isCourtesyOrEmojiOnly($message)) {
            return $silent('courtesy', false);
        }
        return $firstToday('notice') ? $answer('not understood', $External::notUnderstood($guest), true) : $silent('left to the panel');
    }

    /**
     * What OpenAI understood, applied with the system's rules. The answers that confirm, decline or save are the usual
     * ones (they always say what was really saved); the AI writes the rest. null = not usable: the fixed rules decide.
     */
    private function replyExternalWithAi(Guest $guest, Event $event, string $message, array $missing, \Closure $answer): ?\Illuminate\Http\JsonResponse
    {
        $External = \App\Services\ExternalInvitation::class;
        $state = match (true) {
            $guest->status === 'pending' => 'awaiting_attendance',
            $guest->status === 'confirmed' && ($missing[0] ?? null) === 'dietary' => 'awaiting_dietary',
            default => 'completed',
        };
        $decision = (new OpenAiWhatsAppService())->interpretAndReply($guest, $event, $message, $state, $guest->status !== 'attended', $this->personChatting);
        if (!$decision) {
            return null;
        }
        $msgClean = mb_strtolower(trim($message));
        $action = $decision['action'];
        $person = $decision['needs_human'] || self::asksForPlaces($msgClean);
        $this->aiNote = $decision['important_note'] ?: null;
        if ($action === 'stay_silent') {
            return $this->personChatting ? $this->leftToPerson() : null;
        }
        $changes = in_array($action, ['confirm', 'decline', 'update_headcount'], true);
        if ($changes && ($guest->status === 'attended' || $this->answersThePerson($msgClean, 'awaiting_attendance'))) {
            return $this->personChatting ? $this->leftToPerson() : null;
        }
        if ($changes && $this->isUncertainAttendance($msgClean)) {
            return null;
        }

        if ($action === 'decline') {
            if ($guest->status === 'declined') {
                return null;
            }
            $guest->update([
                'status' => 'declined', 'conversation_state' => 'completed',
                'confirmed_adults' => 0, 'confirmed_youth' => 0, 'confirmed_children' => 0, 'confirmed_passes' => 0,
            ]);
            return $answer('declined (AI)', $External::notComing($guest), $person);
        }

        // Food: only if the event asks for it and it wasn't given. "None" has to be about food
        $diet = null;
        if (in_array('dietary', $missing, true) && !in_array($guest->status, ['declined', 'attended'], true)) {
            if ($decision['dietary'] !== null && $this->isValidDietaryText($decision['dietary'])) {
                $diet = $decision['dietary'];
            } elseif ($decision['no_dietary'] && ($missing[0] === 'dietary' || preg_match('/restric|aliment|com(?:o|emos|er|ida)\b|al[eé]rgi/iu', $msgClean))) {
                $diet = 'Sin restricciones';
            }
        }
        $places = max(1, (int) $guest->passes);
        $people = $decision['headcount'] !== null && $decision['headcount'] > 0 ? $decision['headcount'] : null;
        $confirms = $action === 'confirm' && in_array($guest->status, ['pending', 'declined'], true);
        // Giving the data confirms too, unless they aren't sure
        $confirms = $confirms || ($diet !== null && $guest->status === 'pending' && !$this->isUncertainAttendance($msgClean));
        $recount = !$confirms && $changes && $guest->status === 'confirmed' && $people !== null && $people <= $places;
        $tooMany = $changes && $people !== null && $people > $places; // a person decides

        if ($diet !== null) {
            $guest->update(['dietary_restrictions' => $diet]);
        }
        if ($confirms) {
            $this->confirmWholeInvitation($guest);
        }
        if (($confirms || $recount) && $people !== null && $people <= $places) {
            $this->applyHeadcount($guest, $people);
        }
        if ($diet !== null) {
            return $answer('data saved (AI)', $External::saved($guest, null, $diet, str_contains($message, '?'), $confirms), $person || $tooMany || str_contains($message, '?'), $confirms);
        }
        if ($confirms) {
            return $answer('confirmed (AI)', $External::confirmed($guest), $person || $tooMany, true);
        }
        if ($action === 'request_qr' && $guest->status === 'confirmed') {
            return $answer('pass (AI)', $External::pass($guest), $person, true);
        }
        if ($recount) {
            return $answer('people changed (AI)', $External::recounted($guest), $person);
        }
        // Said it was done and it wasn't: the fixed rules answer
        if (in_array($action, ['confirm', 'save_dietary', 'request_qr'], true) || ($action === 'update_headcount' && !$tooMany)) {
            return null;
        }
        // With a person in the chat, only what the AI could really answer
        if ($this->personChatting && ($person || $tooMany || $action !== 'event_question')) {
            return $this->leftToPerson();
        }
        $text = (string) $decision['reply'];
        if (!$event->botAsksDietary() && GuestMessages::asksMenu($text)) {
            $text = GuestMessages::withoutMenuQuestion($text);
            if ($text === '') {
                return null;
            }
        }
        $reply = $External::fromAi($guest, $text, $action === 'event_question');
        return $reply === null ? null : $answer("{$action} (AI)", $reply, $person || $tooMany || $action === 'human_handoff');
    }

    private function confirmWholeInvitation(Guest $guest): void
    {
        $guest->update(['status' => 'confirmed']);
        $this->applyHeadcount($guest, max(1, (int) $guest->passes));
        EventMilestoneService::checkMilestone($guest->event_id);
    }

    private function replyToDocument(Guest $guest, ?Event $event, string $message): \Illuminate\Http\JsonResponse
    {
        $document = self::documentFromText($message);
        if ($document !== null) {
            \Illuminate\Support\Facades\Cache::forget("document_ask:{$guest->id}");
            $guest->update(['document_number' => $document, 'conversation_state' => 'completed']);
            return response()->json([
                'processed' => true,
                'reason' => 'Document number saved',
                'conversation_state' => 'completed',
                'reply' => GuestMessages::documentSaved($guest, $event, $document),
            ]);
        }

        // "Yo ya confirmé": they are right, only the ID number is missing
        if (preg_match('/\bya\s+(?:\p{L}+\s+){0,2}(?:confirm|respond|contest|avis)\p{L}*/iu', $message)
            && \Illuminate\Support\Facades\Cache::add("document_missing_notice:{$guest->id}", true, now()->addDay())) {
            return response()->json([
                'processed' => true,
                'reason' => 'Already confirmed, only the document number is missing',
                'reply' => GuestMessages::confirmedOnlyDocumentMissing($guest),
            ]);
        }

        // Talking to a person: it doesn't count as a failed attempt to give the ID number
        if ($this->personChatting) {
            return $this->leftToPerson();
        }

        // A question in the middle: answer with the event info and ask again (the planner sees it too)
        if (str_contains($message, '?')) {
            $this->needsPerson = true;
            return response()->json([
                'processed' => false,
                'reason' => 'Question in document state',
                'reply' => GuestMessages::eventInfo($guest, $event) . "\n\n" . GuestMessages::documentQuestion(),
            ]);
        }

        // Not understood: ask once more, then close the chat and leave it to the planner
        if (\Illuminate\Support\Facades\Cache::add("document_ask:{$guest->id}", true, now()->addDays(2))) {
            return response()->json([
                'processed' => false,
                'reason' => 'Document number not understood',
                'reply' => GuestMessages::askDocumentAgain($guest),
            ]);
        }
        \Illuminate\Support\Facades\Cache::forget("document_ask:{$guest->id}");
        $guest->update(['conversation_state' => 'completed']);
        $this->needsPerson = true;
        $this->aiNote = 'No pasó su número de cédula por WhatsApp';

        return response()->json([
            'processed' => true,
            'reason' => 'Document number not given',
            'conversation_state' => 'completed',
            'reply' => GuestMessages::documentSkipped($guest, $event),
        ]);
    }

    // From this length a guest's WhatsApp message is treated as a personal note (saved and forwarded)
    private const LONG_MESSAGE_CHARS = 80;

    // Set by replyToGuest when the message needs a person (comment or question after answering):
    // it is highlighted in the panel's "Mensajes" inbox
    private bool $needsPerson = false;

    // Short operational note detected by AI (e.g. seating request or companion change < 80 chars)
    private ?string $aiNote = null;

    // A person of the organization wrote to this guest from the panel a moment ago. The bot stays active (it
    // confirms, saves data and answers what it knows) but leaves to them what is said to them
    private bool $personChatting = false;

    // What that person wrote last, when nothing else was sent after it: the guest is answering THAT.
    // null = the last message the guest got was the bot's
    private ?string $personLastText = null;

    private function detectPersonChatting(Guest $guest): void
    {
        $recent = \App\Models\GuestMessage::where('guest_id', $guest->id)
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')->limit(30)->get(['id', 'author', 'body', 'created_at']);

        // The last thing sent to the guest; several bubbles in a row count as one message
        $last = $recent->skipWhile(fn ($m) => $m->author === 'guest')->takeWhile(fn ($m) => $m->author === 'planner');
        $this->personLastText = $last->isEmpty() ? null : $last->reverse()->pluck('body')->implode("\n");
        $this->personChatting = $this->personLastText !== null
            || $recent->contains(fn ($m) => $m->author === 'planner' && $m->created_at?->gte(now()->subHours(2)));
    }

    private function leftToPerson(): \Illuminate\Http\JsonResponse
    {
        $this->needsPerson = true;
        return response()->json(['processed' => false, 'reason' => 'Said to the person chatting from the panel']);
    }

    /**
     * With a person in the chat the bot only speaks when it did or knows something (confirmed, saved the menu,
     * the deadline...). "I didn't understand", "I'll pass it on to the organization" and "this chat is over"
     * would talk over that person: nothing is sent and the chat is flagged for them.
     */
    private function leaveToPersonIfChatting(string $message, \Illuminate\Http\JsonResponse $response): \Illuminate\Http\JsonResponse
    {
        if (!$this->personChatting) {
            return $response;
        }
        $data = $response->getData(true);
        $answered = !empty($data['reply']) && !empty($data['processed']) && (!$this->needsPerson || isset($data['status']));
        if ($answered) {
            $data['reply'] = GuestMessages::withoutChatEndNote($data['reply']);
        } else {
            unset($data['reply'], $data['media_url']);
            if (!$this->isCourtesyOrEmojiOnly($message)) {
                $this->needsPerson = true;
            }
        }
        $response->setData($data);

        return $response;
    }

    /**
     * "Sí", "no", "ok" right after a person wrote answer that person ("¿es correcto?" - "si"): they only count
     * for the bot when the person asked the same thing the bot is waiting for ("¿vas a venir?").
     */
    private function answersThePerson(string $msgClean, string $currentState): bool
    {
        if ($this->personLastText === null) {
            return false;
        }
        $asked = mb_strtolower($this->personLastText);
        $bare = (bool) preg_match('/^[\s,.!¡]*(?:(?:ok+|okey|okay|dale|bueno|hola+|gracias|no|nada|s[ií]+|claro|obvio|listo|perfecto|genial|exacto|correcto|as[ií] es)[\s,.!]*)+$/u', $msgClean);

        if ($currentState === 'awaiting_dietary') {
            // Without AI any text would be saved as the menu: only what is clearly about food
            $aboutFood = '/restric|aliment|comida|comer|com[eé]s|men[uú]|cel[ií]ac|vegetar|vegan|lactosa|gluten|al[eé]rgi|diab[eé]t/u';
            return !preg_match($aboutFood, $asked) && !preg_match($aboutFood, $msgClean)
                && ($bare || !preg_match('/^(?:ningun[oa]?|sin restricci|como de todo|1$|2$)/u', $msgClean) && $this->headcountFrom($msgClean, 99, false) === null);
        }
        if ($bare) {
            return !(str_contains($asked, '?')
                && preg_match('/\b(?:ven[ií]s|vienen|vas a|van a|asist\p{L}*|acompa[ñn]\p{L}*|confirm\p{L}*|contamos con)/u', $asked)
                && !preg_match('/n[uú]mero|c[eé]dula|correcto|agendad|nombre/u', $asked));
        }
        // "No puedo ahora, después te paso": it isn't about going to the event
        return (bool) preg_match('/\bno puedo\b(?!\s*(?:ir|asistir|estar|acompa|viajar|[.,!]|$))/u', $msgClean);
    }

    // Attendance (and how many) answered: the menu question, unless the event doesn't ask it. With "completed" the
    // chat goes on to the ID number if the event asks for it (see askDocumentIfNeeded).
    private function stateAfterAttendance(?Event $event): string
    {
        return !$event || $event->botAsksDietary() ? 'awaiting_dietary' : 'completed';
    }

    private const HEADCOUNT_WORDS = ['uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10];

    /**
     * How many people the guest says are coming: "somos 3", "vamos los dos", "2 personas", "solo yo"...
     * $bareAnswer also accepts a plain number ("3") and "todos": only when the bot just asked how many.
     */
    private function headcountFrom(string $msgClean, int $places, bool $bareAnswer): ?int
    {
        $num = '(\d{1,2}|uno|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)';
        $toInt = fn ($v) => is_numeric($v) ? (int) $v : (self::HEADCOUNT_WORDS[$v] ?? null);

        if ($bareAnswer) {
            if (preg_match('/^\s*' . $num . '\s*(personas?|adultos?|lugares?)?\s*[.!]*\s*$/u', $msgClean, $m)) {
                return $toInt($m[1]) ?: null;
            }
            if (preg_match('/\b(todos|todas|todo el grupo|completos?)\b/u', $msgClean)) {
                return $places;
            }
        }
        if (preg_match('/\b(s[oó]lo yo|yo s[oó]lo|yo sola|solamente yo|voy s[oó]lo|voy sola|s[oó]lo voy yo)\b/u', $msgClean)) {
            return 1;
        }
        if (preg_match('/\b(vamos|iremos|vamos a ir|somos|venimos|vendremos) (ambos|ambas)\b|\b(ambos|ambas) (vamos|iremos|asistiremos)\b/u', $msgClean)) {
            return 2;
        }
        if (preg_match('/\b(somos|seremos|vamos|iremos|vendremos|venimos|asistimos|asistiremos|estaremos|confirmamos|van|ir[aá]n)\s+(?:a\s+(?:ser|ir)\s+)?(?:s[oó]lo\s+|solamente\s+)?(?:los\s+|las\s+)?' . $num . '\b/u', $msgClean, $m)) {
            return $toInt($m[2]) ?: null;
        }
        if (preg_match('/(?<!de )\b' . $num . '\s+(personas|adultos|lugares|pases)\b/u', $msgClean, $m)) {
            return $toInt($m[1]) ?: null;
        }

        return null;
    }

    // Confirmed people of the invitation: adults first, then youth, then children
    private function applyHeadcount(Guest $guest, int $people): void
    {
        $adults = min($people, (int) $guest->adults);
        $youth = min($people - $adults, (int) $guest->youth);
        $children = min($people - $adults - $youth, (int) $guest->children);
        if ($adults + $youth + $children < $people) {
            $adults = $people - $youth - $children; // invitation without composition
        }

        $guest->update([
            'confirmed_adults' => $adults,
            'confirmed_youth' => $youth,
            'confirmed_children' => $children,
            'confirmed_passes' => $people,
        ]);
    }

    // "Lorena y Claudio lamentan" / "Candela lamenta"
    private function hostsVerb(string $hosts, string $singular, string $plural): string
    {
        return preg_match('/\s(y|e)\s|&|,/iu', $hosts) ? $plural : $singular;
    }

    /**
     * Decides the bot's answer to a guest's WhatsApp message (confirm / decline / menu / reminder
     * of the options) and applies the change to the guest.
     */
    private function replyToGuest(Guest $guest, string $message)
    {
        $event = $guest->event;

        $coupleNames = $event ? ($event->couple_names ?? $event->title) : 'los novios';
        $locationText = ($event && !empty($event->location)) ? "\n📍 *Lugar:* {$event->location}" : "";
        $msgClean = mb_strtolower(trim($message));

        if ($event && !$event->isActive()) {
            if (!$event->is_enabled) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Event is disabled',
                    'reply' => GuestMessages::eventPaused($guest),
                ]);
            }
            return response()->json([
                'processed' => true,
                'reason' => 'Event has ended or is inactive',
                'reply' => GuestMessages::eventPassed($guest, $event),
            ]);
        }

        // "Ver invitación" (button of the official API greeting): the invitation configured in the event,
        // with its photo, exactly as it is sent through the Baileys bot
        if (preg_match('/^ver (la |mi )?invitaci[oó]n$/u', $msgClean)) {
            $media = null;
            if ($event && !empty($event->cover_photo_path)) {
                $disk = \Illuminate\Support\Facades\Storage::disk('public');
                $media = $disk->exists($event->cover_photo_path) ? $disk->path($event->cover_photo_path) : $event->cover_photo_url;
            }
            return response()->json(array_filter([
                'processed' => true,
                'reason' => 'Invitation requested',
                'reply' => \App\Services\WhatsAppMessage::build($guest, 'invitation'),
                'media_url' => $media,
            ]));
        }

        $currentState = $guest->conversation_state ?? 'awaiting_attendance';
        // A guest with pending status is always awaiting attendance, even if state was completed earlier
        if ($guest->status === 'pending') {
            $currentState = 'awaiting_attendance';
        }

        // Asked the menu before the option was turned off: that step is over, only its answer is still taken
        $menuDropped = self::menuStepDropped($guest);
        $lateMenu = $menuDropped ? $this->lateMenuAnswer($message, $msgClean) : null;
        if ($menuDropped) {
            $currentState = 'completed';
            if ($lateMenu === 'Sin restricciones') {
                return $this->saveLateMenu($guest, $event, $lateMenu); // "no" here is never "I'm not going"
            }
        }

        // ID number sent at any point (event with rsvp_fields.bot_document, e.g. asked in the invitation
        // text): saved in the guest's cédula. Only when the message is just the number or says it is a
        // cédula, so amounts or other numbers are never taken; the number is never sent to OpenAI.
        if ($currentState !== 'awaiting_document' && $event?->asksOnRsvp('bot_document')
            && ($document = self::documentFromText($message)) !== null) {
            $rest = self::withoutDocument($message);
            // "Amira Sardi 7527375": the number with the guest's own name is just the ID number too
            $onlyDocument = !preg_match('/[\p{L}\p{N}]/u', $rest) || self::isOwnName($guest, $rest);
            if ($onlyDocument || preg_match('/c[eé]dula|\bc\.?\s?i\b|documento/iu', $message)) {
                $guest->update(['document_number' => $document]);
                if ($onlyDocument) {
                    return response()->json([
                        'processed' => true,
                        'reason' => 'Document number saved',
                        'reply' => GuestMessages::documentReceived($guest, $document, $currentState),
                    ]);
                }
                // "Mi cédula es 1234567 y confirmo": the rest of the message follows the normal flow
                $message = $rest;
                $msgClean = mb_strtolower(trim($rest));
            }
        }

        // Pure emojis / punctuation without letters or numbers (e.g. "🙌", "👍", "...")
        if (!preg_match('/[\p{L}\p{N}]/u', $message)) {
            if ($currentState === 'awaiting_dietary') {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Emoji-only reply in dietary state',
                    'reply' => GuestMessages::thanksAskMenuAgain($guest),
                ]);
            }
            if ($currentState === 'awaiting_document') {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Emoji-only reply in document state',
                    'reply' => GuestMessages::askDocumentAgain($guest),
                ]);
            }
            if ($currentState === 'awaiting_count') {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Emoji-only reply in headcount state',
                    'reply' => GuestMessages::askHeadcountAgain($guest),
                ]);
            }
            if ($currentState === 'awaiting_attendance') {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Emoji-only reply in attendance state',
                    'reply' => GuestMessages::askAttendance($guest, $event),
                ]);
            }
            // On completed chats, stay silent for pure emoji reactions/acks
            return response()->json(['processed' => false, 'reason' => 'Emoji-only reply on completed chat']);
        }

        // Asking for the ID number (event with rsvp_fields.bot_document): handled here, never sent to OpenAI.
        // A clear "we can't go" goes on to the normal flow as a new answer.
        if ($currentState === 'awaiting_document') {
            if (preg_match(self::STRONG_DECLINE_PATTERN, $msgClean)) {
                $currentState = 'awaiting_attendance';
            } else {
                return $this->replyToDocument($guest, $event, $message);
            }
        }

        // 1.5. Conversational AI (OpenAI): handles natural language replies, combined answers (e.g.
        // "vamos 2 y soy celíaco"), event questions (dress code, timing, gifts) and edge cases.
        // Literal quick-reply buttons ("1"/"2") stay on the 0 ms deterministic path; if OpenAI is
        // disabled or unavailable, everything falls through to the built-in rules below.
        $isExactQuickButton = $currentState === 'awaiting_attendance'
            && in_array($msgClean, ['1', '1️⃣', '2', '2️⃣'], true);
        if (!$isExactQuickButton && OpenAiWhatsAppService::isEnabled()) {
            $aiResponse = $this->replyWithOpenAi($guest, $event, $message, $currentState);
            $aiResponse = $aiResponse ? $this->withoutAiMenuQuestion($event, $aiResponse) : null;
            if ($aiResponse !== null) {
                return $aiResponse;
            }
        }
        if ($lateMenu !== null) {
            return $this->saveLateMenu($guest, $event, $lateMenu);
        }

        if ($this->answersThePerson($msgClean, $currentState)) {
            return $this->leftToPerson();
        }

        // 2. Guest who already answered and writes again: a conversation, not the same status card every time
        if ($currentState === 'completed') {
            $isAttending = in_array($guest->status, ['confirmed', 'attended']);
            $deadline = $event?->rsvpDeadline();
            $canChange = $guest->status !== 'attended' && (!$deadline || now()->lessThanOrEqualTo($deadline));

            // Detect decline or confirm intent for guests changing their mind
            $strongDeclineCheck = (bool) preg_match(self::STRONG_DECLINE_PATTERN, $msgClean);
            $isShortAnswerCheck = mb_strlen($msgClean) <= 15 && !preg_match('/^no s[eé]\b/u', $msgClean);
            $changeToNo = $strongDeclineCheck
                || in_array($msgClean, ['2', '2️⃣', 'no', 'cancelar', 'rechazar', 'no podre', 'no podré', 'no voy', 'no asisto', 'no asistire', 'no asistiré'])
                || ($isShortAnswerCheck && preg_match('/^(2\b|2️⃣|cancelar|rechazar|no\b)/iu', $msgClean))
                || preg_match('/\b(no puedo|no podre|no podré|no voy|no asisto|no asistire|no asistiré|no podremos)\b/iu', $msgClean);

            $changeToYes = in_array($msgClean, ['1', '1️⃣', 'confirmar', 'confirmo', 'confirm', 'confirn', 'si', 'sí', 'asistire', 'asistiré', 'asisto', 'voy', 'claro', 'obvio'])
                || ($isShortAnswerCheck && preg_match('/^(1\b|1️⃣|confirm|confirn|si\b|sí\b|asist|voy\b)/iu', $msgClean))
                || preg_match('/\b(confirmar|confirmo|confirmamos|confirmacion|confirmación|confirm|confirn|asistire|asistiré|asisto|asistiremos)\b/i', $msgClean);

            if ($canChange && (($changeToYes && !$isAttending) || ($changeToNo && $isAttending))) {
                // Changed their mind before the deadline: process it as a new answer (steps 3 / 4 below)
                $currentState = 'awaiting_attendance';
            } else {

                // "Somos 2" / "al final vamos 4": change how many are coming
                $people = $isAttending ? $this->headcountFrom($msgClean, (int) $guest->passes, false) : null;
                if ($people !== null) {
                    if ($people > (int) $guest->passes) {
                        $this->needsPerson = true;
                        return response()->json(['processed' => true, 'reason' => 'Headcount over invitation', 'reply' => GuestMessages::headcountReview($guest, $event)]);
                    }
                    if ($canChange) {
                        $this->applyHeadcount($guest, $people);
                        return response()->json(['processed' => true, 'reason' => 'Headcount updated', 'reply' => GuestMessages::headcountUpdated($guest, $people)]);
                    }
                    $this->needsPerson = true; // after the deadline a person decides
                }

                // Asks for the entry pass
                if ($isAttending && preg_match('/\b(qr|pase|entrada|c[oó]digo)\b/iu', $msgClean)) {
                    return response()->json([
                        'processed' => true,
                        'reason' => 'QR requested',
                        'reply' => GuestMessages::passAgain($guest),
                        'media_url' => "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=" . urlencode($guest->token),
                    ]);
                }

                // A question about the event: answer it (and the planner gets it too)
                if (str_contains($message, '?') || preg_match('/\b(hora|horario|direcci[oó]n|ubicaci[oó]n|d[oó]nde|lugar|vestimenta|dress|estacionamiento)\b/iu', $msgClean)) {
                    $this->needsPerson = true;
                    return response()->json([
                        'processed' => true,
                        'reason' => 'Question after answering',
                        'reply' => GuestMessages::eventInfo($guest, $event),
                    ]);
                }

                // Any other comment after answering: it's an automatic chat and it's over, with who to contact.
                // Answer once per day, then silence, and flag for the planner in the panel.
                // (The ID number is still to be asked: the chat isn't over, see askDocumentIfNeeded)
                if ($menuDropped && $guest->status === 'confirmed' && $event->asksOnRsvp('bot_document') && trim((string) $guest->document_number) === '') {
                    $this->needsPerson = $this->needsPerson || !$this->isCourtesyOrEmojiOnly($message);
                    return response()->json(['processed' => false, 'reason' => 'Menu step dropped', 'reply' => GuestMessages::alreadyConfirmed($guest)]);
                }
                $this->needsPerson = true;
                if (\Illuminate\Support\Facades\Cache::add("chat_closed:{$guest->id}", true, now()->addDay())) {
                    return response()->json([
                        'processed' => true,
                        'reason' => 'Conversation finished: automatic notice',
                        'reply' => GuestMessages::chatFinished($guest, $event),
                    ]);
                }

                return response()->json(['processed' => false, 'reason' => 'Conversation finished: no answer']);
            }
        }

        // Clear "we can't go" phrases (valid in any state, even while asking the menu or how many)
        $strongDecline = (bool) preg_match(self::STRONG_DECLINE_PATTERN, $msgClean);

        // Group invitation just confirmed: how many are coming ("3", "todos", "somos 2"...)
        if ($currentState === 'awaiting_count' && !$strongDecline) {
            $places = (int) $guest->passes;
            $people = $this->headcountFrom($msgClean, $places, true);

            if ($people !== null && $people > $places) {
                $this->needsPerson = true;
                return response()->json(['processed' => true, 'reason' => 'Headcount over invitation', 'reply' => GuestMessages::headcountTooMany($guest, $event)]);
            }
            if ($people !== null) {
                $this->applyHeadcount($guest, $people);
                $guest->update(['conversation_state' => $this->stateAfterAttendance($event)]);
                return response()->json(['processed' => true, 'reason' => 'Headcount saved', 'reply' => GuestMessages::headcountSaved($guest, $people)]);
            }

            if ($this->personChatting) {
                return $this->leftToPerson();
            }

            // Not understood: ask once more, then keep the whole invitation and move on
            if (mb_strlen($message) >= self::LONG_MESSAGE_CHARS) {
                $this->needsPerson = true;
            }
            if (\Illuminate\Support\Facades\Cache::add("headcount_ask:{$guest->id}", true, now()->addDays(2))) {
                return response()->json(['processed' => false, 'reason' => 'Headcount not understood', 'reply' => GuestMessages::askHeadcountAgain($guest)]);
            }
            \Illuminate\Support\Facades\Cache::forget("headcount_ask:{$guest->id}");
            $guest->update(['conversation_state' => $this->stateAfterAttendance($event)]);
            return response()->json(['processed' => true, 'reason' => 'Headcount kept as invited', 'reply' => GuestMessages::headcountKeptAll($guest)]);
        }

        // While asking the menu, "No" means "no restrictions", not "I'm not going"
        $answeringMenu = $currentState === 'awaiting_dietary' && $guest->status === 'confirmed';

        // Hesitant / conditional replies ("si consigo niñera voy", "todavía no sé", "te aviso") must not be
        // confirmed or declined prematurely
        if ($currentState === 'awaiting_attendance' && $this->isUncertainAttendance($msgClean)) {
            return response()->json([
                'processed' => false,
                'reason' => 'Uncertain or conditional attendance reply',
                'reply' => GuestMessages::uncertainAttendance($guest, $event),
            ]);
        }

        // 3. Check for direct decline first to avoid positive matching on phrases like "no confirmo"
        // "Starts with 2 / no" only counts in very short answers ("2", "No", "No, gracias"): "2 personas vamos" or "No sé si llego, pero voy" are not a decline
        $isShortAnswer = mb_strlen($msgClean) <= 15 && !preg_match('/^no s[eé]\b/u', $msgClean);
        $isDecline = $strongDecline || !$answeringMenu && (in_array($msgClean, ['2', '2️⃣', 'no', 'cancelar', 'rechazar', 'no podre', 'no podré', 'no voy', 'no asisto'])
            || ($isShortAnswer && preg_match('/^(2\b|2️⃣|cancelar|rechazar|no\b)/iu', $msgClean))
            || preg_match('/\b(no puedo|no podre|no podré|no voy|no asisto|no asistire|no asistiré|no podremos)\b/iu', $msgClean));

        if ($isDecline) {
            $guest->update([
                'status' => 'declined',
                'conversation_state' => 'completed',
                'confirmed_adults' => 0,
                'confirmed_youth' => 0,
                'confirmed_children' => 0,
                'confirmed_passes' => 0,
            ]);

            $deadline = $event?->rsvpDeadline();
            $reply = GuestMessages::declined($guest, $event, $deadline && now()->lessThanOrEqualTo($deadline) ? $deadline : null);

            return response()->json([
                'processed' => true,
                'status' => 'declined',
                'conversation_state' => 'completed',
                'guest' => $guest,
                'reply' => $reply
            ]);
        }

        // 4. Check for direct confirm command ("1", "si", "confirmar", "confirmo", "confirm", "confirn", etc.)
        $isConfirm = in_array($msgClean, ['1', '1️⃣', 'confirmar', 'confirmo', 'confirm', 'confirn', 'si', 'sí', 'asistire', 'asistiré', 'asisto', 'voy', 'claro', 'obvio'])
            || ($isShortAnswer && preg_match('/^(1\b|1️⃣|confirm|confirn|si\b|sí\b|asist|voy\b)/iu', $msgClean))
            || preg_match('/\b(confirmar|confirmo|confirmamos|confirmacion|confirmación|confirm|confirn|asistire|asistiré|asisto|asistiremos)\b/i', $msgClean)
            || ($currentState === 'awaiting_attendance' && self::isPlainYes($msgClean))
            // "Vamos 3" / "somos 2 personas" as the first answer is a yes with a headcount
            || ($currentState === 'awaiting_attendance' && $this->headcountFrom($msgClean, max(1, (int) $guest->passes), false) !== null);

        // Already confirmed and being asked the menu: "sí" is not a new confirmation
        if ($isConfirm && $answeringMenu) {
            return response()->json(['processed' => false, 'reason' => 'Yes while asking the menu', 'reply' => GuestMessages::askMenu($guest)]);
        }

        if ($isConfirm) {
            // 1 adult only for an invitation without composition: a youth-only invitation is 0 adults + 1 youth, not 2 people
            $confAdults = ((int) $guest->adults + (int) $guest->youth + (int) $guest->children) > 0 ? (int) $guest->adults : 1;
            $confPasses = max(1, (int) $guest->adults + (int) $guest->youth + (int) $guest->children);

            // Group invitation: the whole group is confirmed until they say how many ("sí, vamos 3" says it already)
            $people = $confPasses > 1 ? $this->headcountFrom($msgClean, $confPasses, false) : null;
            $askHeadcount = $confPasses > 1 && ($people === null || $people > $confPasses);
            // Invited alone but says they are more: a person (the planner) has to decide
            if ($confPasses === 1 && ($this->headcountFrom($msgClean, 1, false) ?? 0) > 1) {
                $this->needsPerson = true;
            }
            \Illuminate\Support\Facades\Cache::forget("headcount_ask:{$guest->id}");

            $guest->update([
                'status' => 'confirmed',
                'conversation_state' => $askHeadcount ? 'awaiting_count' : $this->stateAfterAttendance($event),
                'confirmed_adults' => $confAdults,
                'confirmed_youth' => $guest->youth,
                'confirmed_children' => $guest->children,
                // Confirm the whole invitation, including companions
                'confirmed_passes' => $confPasses,
            ]);
            if (!$askHeadcount && $people !== null) {
                $this->applyHeadcount($guest, $people);
            }

            $qrUrl = "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=" . urlencode($guest->token);

            $reply = GuestMessages::confirmed($guest, $event, $askHeadcount);

            EventMilestoneService::checkMilestone($guest->event_id);

            return response()->json([
                'processed' => true,
                'status' => 'confirmed',
                'conversation_state' => $guest->conversation_state,
                'guest' => $guest,
                'reply' => $reply,
                'media_url' => $qrUrl
            ]);
        }

        // 5. Handle thread state machine if awaiting_dietary
        if ($currentState === 'awaiting_dietary') {
            $isGreeting = in_array($msgClean, ['hola', 'buenas', 'buen dia', 'buenas tardes', 'buenas noches', 'info', 'hola!', 'holaa', 'como estas', 'quien habla']);
            if ($isGreeting) {
                $reply = GuestMessages::askMenu($guest);
                return response()->json([
                    'processed' => false,
                    'reason' => 'Greeting in dietary state',
                    'reply' => $reply
                ]);
            }

            // A long message here is a personal note, not a menu preference: keep asking for the menu
            if (mb_strlen($message) >= self::LONG_MESSAGE_CHARS) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Long message in dietary state',
                    'reply' => GuestMessages::thanksAndAskMenu($guest, $event),
                ]);
            }

            // "Somos 2 personas" is not a menu: it is how many are coming
            $people = $this->headcountFrom($msgClean, (int) $guest->passes, false);
            if ($people !== null) {
                if ($people > (int) $guest->passes) {
                    $this->needsPerson = true;
                    return response()->json(['processed' => true, 'reason' => 'Headcount over invitation', 'reply' => GuestMessages::headcountReview($guest, $event)]);
                }
                $this->applyHeadcount($guest, $people);
                return response()->json(['processed' => true, 'reason' => 'Headcount updated in menu step', 'reply' => GuestMessages::headcountSaved($guest, $people)]);
            }

            $noDietary = (bool) preg_match('/^(ninguna|ninguno|ningun|ningún|no|nada|ninguna restricci[oó]n|sin restricci[oó]n|sin restricciones|normal|todo bien|como de todo|comemos de todo|est[aá]ndar)[.!,\s]*$/iu', $msgClean);
            if (!$noDietary) {
                // A question during the dietary step is not a dietary restriction
                if (str_contains($message, '?')) {
                    $this->needsPerson = true;
                    return response()->json([
                        'processed' => false,
                        'reason' => 'Question in dietary state',
                        'reply' => GuestMessages::eventInfo($guest, $event) . "\n\n" . GuestMessages::askMenu($guest),
                    ]);
                }
                // Pure courtesy / thanks / emojis ("¡Gracias!", "Nos vemos!", "Genial") must not pollute dietary_restrictions
                if (!$this->isValidDietaryText($message)) {
                    return response()->json([
                        'processed' => false,
                        'reason' => 'Non-dietary courtesy text in dietary state',
                        'reply' => GuestMessages::thanksAskMenuAgain($guest),
                    ]);
                }
            }
            $dietaryText = $noDietary ? 'Sin restricciones' : trim($message);

            $guest->update([
                'dietary_restrictions' => $dietaryText,
                'conversation_state' => 'completed',
            ]);

            $qrUrl = "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=" . urlencode($guest->token);

            $reply = GuestMessages::menuSaved($guest, $event, $noDietary ? null : $dietaryText);

            return response()->json([
                'processed' => true,
                'status' => $guest->status,
                'conversation_state' => 'completed',
                'guest' => $guest,
                'reply' => $reply,
                'media_url' => $qrUrl
            ]);
        }

        // A question before answering: reply to it (and then ask again) instead of repeating the same text
        if (mb_strlen($message) < self::LONG_MESSAGE_CHARS) {
            $deadline = $event?->rsvpDeadline();
            if (self::asksDeadline($msgClean) && $deadline && now()->lessThanOrEqualTo($deadline)) {
                return response()->json([
                    'processed' => true,
                    'reason' => 'Deadline question before answering',
                    'reply' => GuestMessages::deadlineInfo($guest, $deadline),
                ]);
            }
            if (self::asksForPlaces($msgClean)) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => true,
                    'reason' => 'Places question before answering',
                    'reply' => GuestMessages::placesInfo($guest, $event),
                ]);
            }
            if (self::isQuestion($msgClean) || self::asksDeadline($msgClean)) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => true,
                    'reason' => 'Question before answering',
                    'reply' => GuestMessages::eventInfo($guest, $event) . "\n\n" . GuestMessages::attendanceQuestion(),
                ]);
            }
        }

        // Default: awaiting_attendance fallback for greetings or unknown text.
        // A long message is answered as such (it is forwarded to the planner by handleIncomingWhatsApp)
        $reply = mb_strlen($message) >= self::LONG_MESSAGE_CHARS
            ? GuestMessages::thanksAndAskAttendance($guest, $event)
            : GuestMessages::askAttendance($guest, $event);

        return response()->json([
            'processed' => false,
            'reason' => 'Awaiting valid attendance option',
            'reply' => $reply
        ]);
    }

    /**
     * Executes an OpenAI conversational decision while strictly enforcing all RSVP business rules
     * (pass caps, deadlines, milestone checks, state transitions and automatic QR pass delivery).
     * Returns null when OpenAI is unavailable so replyToGuest falls back to the deterministic rules.
     */
    private function replyWithOpenAi(Guest $guest, ?Event $event, string $message, string $currentState): ?\Illuminate\Http\JsonResponse
    {
        $deadline = $event?->rsvpDeadline();
        $canChange = $guest->status !== 'attended' && (!$deadline || now()->lessThanOrEqualTo($deadline));
        $isAttending = in_array($guest->status, ['confirmed', 'attended'], true);
        $places = max(1, (int) $guest->passes);
        $qrUrl = "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=" . urlencode($guest->token);

        $decision = (new OpenAiWhatsAppService())->interpretAndReply($guest, $event, $message, $currentState, $canChange, $this->personChatting);
        if (!$decision) {
            return null;
        }

        $action = $decision['action'];
        $msgClean = mb_strtolower(trim($message));
        if ($action === 'stay_silent') {
            $this->aiNote = $decision['important_note'] ?: null;
            return $this->personChatting ? $this->leftToPerson() : null;
        }
        // Guardrail: a bare "sí" / "no" to a person's question about something else never changes the attendance
        if (in_array($action, ['confirm', 'decline'], true) && $currentState !== 'awaiting_dietary'
            && $this->answersThePerson($msgClean, $currentState)) {
            return $this->leftToPerson();
        }
        $headcount = $decision['headcount'];
        $dietary = $decision['dietary'];
        $noDietary = $decision['no_dietary'];
        $reply = $decision['reply'];
        $asksMenu = !$event || $event->botAsksDietary();
        if (!$asksMenu) {
            $noDietary = false;
        }

        // Asking for places for someone else is always seen by a person, whatever the AI decided
        if ($decision['needs_human'] || self::asksForPlaces($msgClean)) {
            $this->needsPerson = true;
        }
        if (!empty($decision['important_note'])) {
            $this->aiNote = $decision['important_note'];
        }

        // Guardrail: never lock in a confirmation or decline on clearly conditional/hesitant text
        if ($currentState === 'awaiting_attendance' && in_array($action, ['confirm', 'decline'], true) && $this->isUncertainAttendance($msgClean)) {
            return response()->json([
                'processed' => false,
                'reason' => 'Uncertain attendance guarded (AI)',
                'reply' => GuestMessages::uncertainAttendance($guest, $event),
            ]);
        }

        // Guardrail: ignore invalid dietary strings (greetings, thanks, questions, URLs, pure symbols)
        if (!$noDietary && $dietary !== null && !$this->isValidDietaryText($dietary)) {
            $dietary = null;
        }

        if ($action === 'confirm') {
            if ($currentState === 'completed' && !$canChange && !$isAttending) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => false,
                    'reason' => 'Confirm attempt after deadline (AI)',
                    'reply' => $reply,
                ]);
            }

            // Already confirmed while asking for dietary restrictions: don't re-trigger confirmation
            if ($isAttending && ($currentState === 'awaiting_dietary' || self::menuStepDropped($guest))) {
                if ($noDietary || $dietary !== null) {
                    $guest->update([
                        'dietary_restrictions' => $noDietary ? 'Sin restricciones' : $dietary,
                        'conversation_state' => 'completed',
                    ]);
                    return response()->json([
                        'processed' => true,
                        'status' => $guest->status,
                        'conversation_state' => 'completed',
                        'guest' => $guest->fresh(),
                        'reply' => $reply,
                        'media_url' => $qrUrl,
                    ]);
                }
                return response()->json([
                    'processed' => false,
                    'reason' => 'Confirm while awaiting dietary (AI)',
                    'reply' => $reply,
                ]);
            }

            // 1 adult only for an invitation without composition: a youth-only invitation is 0 adults + 1 youth, not 2 people
            $confAdults = ((int) $guest->adults + (int) $guest->youth + (int) $guest->children) > 0 ? (int) $guest->adults : 1;
            $confPasses = max(1, (int) $guest->adults + (int) $guest->youth + (int) $guest->children);

            $validHeadcount = null;
            $askedOverCap = false;
            if ($headcount !== null && $headcount > $confPasses) {
                $this->needsPerson = true;
                $askedOverCap = true;
            } elseif ($headcount !== null && $headcount >= 1) {
                $validHeadcount = $headcount;
            }

            $hasDietaryAnswer = $noDietary || ($dietary !== null && $dietary !== '');
            $askHeadcount = $confPasses > 1 && $validHeadcount === null && !$askedOverCap;
            $nextState = $askHeadcount ? 'awaiting_count' : ($hasDietaryAnswer ? 'completed' : $this->stateAfterAttendance($event));

            \Illuminate\Support\Facades\Cache::forget("headcount_ask:{$guest->id}");
            \Illuminate\Support\Facades\Cache::forget("chat_closed:{$guest->id}");

            $update = [
                'status' => 'confirmed',
                'conversation_state' => $nextState,
                'confirmed_adults' => $confAdults,
                'confirmed_youth' => $guest->youth,
                'confirmed_children' => $guest->children,
                'confirmed_passes' => $confPasses,
            ];
            if ($hasDietaryAnswer) {
                $update['dietary_restrictions'] = $noDietary ? 'Sin restricciones' : $dietary;
            }

            $guest->update($update);
            if ($validHeadcount !== null) {
                $this->applyHeadcount($guest, $validHeadcount);
            }

            EventMilestoneService::checkMilestone($guest->event_id);

            // The event doesn't ask the menu but the AI did: the usual text instead
            if (!$asksMenu && !$hasDietaryAnswer && GuestMessages::asksMenu($reply)) {
                $reply = $askedOverCap ? GuestMessages::headcountReview($guest, $event) : GuestMessages::confirmed($guest, $event, $askHeadcount);
            }

            return response()->json([
                'processed' => true,
                'status' => 'confirmed',
                'conversation_state' => $guest->conversation_state,
                'guest' => $guest->fresh(),
                'reply' => $reply,
                'media_url' => $qrUrl,
            ]);
        }

        if ($action === 'decline') {
            if ($currentState === 'completed' && !$canChange) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => false,
                    'reason' => 'Decline attempt after deadline (AI)',
                    'reply' => $reply,
                ]);
            }

            $guest->update([
                'status' => 'declined',
                'conversation_state' => 'completed',
                'confirmed_adults' => 0,
                'confirmed_youth' => 0,
                'confirmed_children' => 0,
                'confirmed_passes' => 0,
            ]);

            return response()->json([
                'processed' => true,
                'status' => 'declined',
                'conversation_state' => 'completed',
                'guest' => $guest->fresh(),
                'reply' => $reply,
            ]);
        }

        if ($action === 'update_headcount') {
            if ($headcount === null || $headcount < 1) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Headcount not specified (AI)',
                    'reply' => $reply,
                ]);
            }

            if ($headcount > $places) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => true,
                    'reason' => 'Headcount over invitation (AI)',
                    'reply' => $reply,
                ]);
            }

            if ($currentState === 'completed' && !$canChange) {
                $this->needsPerson = true;
                return response()->json([
                    'processed' => false,
                    'reason' => 'Headcount change after deadline (AI)',
                    'reply' => $reply,
                ]);
            }

            $newlyConfirmed = false;
            if (!$isAttending) {
                $guest->update(['status' => 'confirmed']);
                EventMilestoneService::checkMilestone($guest->event_id);
                $newlyConfirmed = true;
            }

            $this->applyHeadcount($guest, $headcount);

            $hasDietaryAnswer = $noDietary || ($dietary !== null && $dietary !== '');
            $attachQr = $newlyConfirmed;
            if ($hasDietaryAnswer) {
                $guest->update([
                    'dietary_restrictions' => $noDietary ? 'Sin restricciones' : $dietary,
                    'conversation_state' => 'completed',
                ]);
                $attachQr = true;
            } elseif ($currentState === 'awaiting_count' || $newlyConfirmed) {
                $guest->update(['conversation_state' => $this->stateAfterAttendance($event)]);
            }

            if (!$asksMenu && !$hasDietaryAnswer && GuestMessages::asksMenu($reply)) {
                $reply = $currentState === 'completed' ? GuestMessages::headcountUpdated($guest, $headcount) : GuestMessages::headcountSaved($guest, $headcount);
            }

            $payload = [
                'processed' => true,
                'reason' => 'Headcount updated (AI)',
                'status' => $guest->status,
                'conversation_state' => $guest->conversation_state,
                'guest' => $guest->fresh(),
                'reply' => $reply,
            ];
            if ($attachQr) {
                $payload['media_url'] = $qrUrl;
            }

            return response()->json($payload);
        }

        if ($action === 'save_dietary') {
            // Nobody asked about the menu: only a restriction they tell on their own is saved ("no", "nada" or
            // "gracias" are about something else)
            if (!$asksMenu && $dietary === null) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Menu not asked in this event (AI)',
                    'reply' => GuestMessages::asksMenu($reply) ? GuestMessages::chatFinished($guest, $event) : $reply,
                ]);
            }

            if (!$isAttending && $currentState !== 'awaiting_dietary') {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Dietary before confirmation (AI)',
                    'reply' => $reply,
                ]);
            }

            if (!$noDietary && $dietary === null && !$this->isValidDietaryText($message)) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Non-dietary courtesy text guarded (AI)',
                    'reply' => GuestMessages::thanksAskMenuAgain($guest),
                ]);
            }

            $dietaryText = $noDietary ? 'Sin restricciones' : ($dietary ?: trim($message));
            $guest->update([
                'dietary_restrictions' => $dietaryText,
                'conversation_state' => 'completed',
            ]);

            return response()->json([
                'processed' => true,
                'status' => $guest->status,
                'conversation_state' => 'completed',
                'guest' => $guest->fresh(),
                'reply' => $reply,
                'media_url' => $qrUrl,
            ]);
        }

        if ($action === 'request_qr') {
            if ($isAttending) {
                return response()->json([
                    'processed' => true,
                    'reason' => 'QR requested (AI)',
                    'reply' => $reply,
                    'media_url' => $qrUrl,
                ]);
            }

            return response()->json([
                'processed' => false,
                'reason' => 'QR requested before confirmation (AI)',
                'reply' => $reply,
            ]);
        }

        if ($action === 'event_question') {
            return response()->json([
                'processed' => true,
                'reason' => 'Event question answered (AI)',
                'reply' => $reply,
            ]);
        }

        if ($action === 'clarify') {
            return response()->json([
                'processed' => false,
                'reason' => 'Awaiting clarification (AI)',
                'reply' => $reply,
            ]);
        }

        // human_handoff: flag for the planner; once the conversation is completed, reply at most once per day
        $this->needsPerson = true;
        if ($currentState === 'completed') {
            if (\Illuminate\Support\Facades\Cache::add("chat_closed:{$guest->id}", true, now()->addDay())) {
                return response()->json([
                    'processed' => true,
                    'reason' => 'Human handoff after completion (AI)',
                    'reply' => $reply,
                ]);
            }
            return response()->json([
                'processed' => false,
                'reason' => 'Conversation finished: no answer (AI)',
            ]);
        }

        return response()->json([
            'processed' => true,
            'reason' => 'Human handoff (AI)',
            'reply' => $reply,
        ]);
    }

    /**
     * Handles voice notes, images, videos, documents or stickers sent without text so they are
     * logged in the panel, flagged for attention, and politely answered instead of silently dropped.
     */
    private function replyToMediaOnly(Guest $guest, ?Event $event, string $mediaType): \Illuminate\Http\JsonResponse
    {
        $currentState = $guest->conversation_state ?? 'awaiting_attendance';
        if ($guest->status === 'pending') {
            $currentState = 'awaiting_attendance';
        } elseif (self::menuStepDropped($guest)) {
            $currentState = 'completed';
        }

        // Stickers on already-completed chats are usually friendly reactions: log silently, don't nag
        if ($mediaType === 'sticker' && $currentState === 'completed') {
            return response()->json(['processed' => false, 'reason' => 'Sticker on completed chat']);
        }

        $this->needsPerson = true;

        // A person is chatting: they will see the file, the bot doesn't answer it
        if ($this->personChatting) {
            return response()->json(['processed' => false, 'reason' => 'Media during active human chat']);
        }

        if ($event && !$event->isActive()) {
            if (!$event->is_enabled) {
                return response()->json([
                    'processed' => false,
                    'reason' => 'Event is disabled',
                    'reply' => GuestMessages::eventPaused($guest),
                ]);
            }
            return response()->json([
                'processed' => true,
                'reason' => 'Event has ended or is inactive',
                'reply' => GuestMessages::eventPassed($guest, $event),
            ]);
        }

        // Avoid spamming if a guest sends several photos or stickers in a row
        if (!\Illuminate\Support\Facades\Cache::add("media_notice:{$guest->id}", true, now()->addMinutes(10))) {
            return response()->json(['processed' => false, 'reason' => 'Media notice already sent recently']);
        }

        return response()->json([
            'processed' => false,
            'reason' => "Unsupported media without text ({$mediaType})",
            'reply' => GuestMessages::cannotProcessMedia($guest, $event, $mediaType, $currentState),
        ]);
    }

    /**
     * Removes zero-width characters and normalizes whitespace on incoming WhatsApp messages.
     */
    private function normalizeIncomingText(string $raw): string
    {
        $clean = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{FEFF}]/u', '', $raw) ?? $raw;
        $clean = preg_replace('/[ \t]+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace("/\r\n?/", "\n", $clean) ?? $clean;
        return trim($clean);
    }

    /**
     * Detects hesitant or conditional attendance replies ("si consigo niñera voy", "todavía no sé",
     * "te aviso mañana") so the bot does not lock them in as confirmed or declined prematurely.
     */
    private function isUncertainAttendance(string $msgClean): bool
    {
        // Explicit firm confirmation ("voy seguro", "confirmo") unless paired with a future-date deferral
        $hasFutureDeferral = (bool) preg_match('/\b(confirmo|confirmamos|aviso|avisamos)\s+(ma[ñn]ana|despu[eé]s|luego|m[aá]s adelante|m[aá]s tarde|en unos d[ií]as|esta semana|la semana)\b/iu', $msgClean);
        if (!$hasFutureDeferral && preg_match('/\b(confirmo|confirmamos|voy seguro|vamos seguro|asistimos seguro)\b/iu', $msgClean)) {
            return false;
        }

        return $hasFutureDeferral || (bool) preg_match(
            '/\b(todav[ií]a no s[eé]|a[uú]n no s[eé]|no s[eé] si|no estoy segur[oa]|no estamos segur[oa]s|te aviso|les aviso|aviso ma[ñn]ana|aviso despu[eé]s|aviso luego|capaz que|tal vez|quiz[aá]s?|depende de|tengo que ver|voy a ver|vamos a ver|veremos|si consigo|si puedo voy|si podemos vamos|si llego voy|si me dan permiso|ojal[aá] pueda|ojal[aá] podamos|creo que s[ií]|creo que no)\b/iu',
            $msgClean
        );
    }

    /**
     * "Ok, si voy", "dale, voy", "hola! sí, ahí estaremos": a yes with courtesy words around it. The WHOLE
     * message has to be made of those words, so "ok, si puedo voy" or "si voy les aviso" never count.
     */
    private static function isPlainYes(string $msgClean): bool
    {
        $courtesy = 'ok+|okey|okay|dale|listo|bueno|hola+|buenas(?: tardes| noches)?|buen d[ií]a|buenos d[ií]as|muchas gracias|gracias|perfecto|genial|claro(?: que)?|obvio(?: que)?|por supuesto(?: que)?|seguro|con gusto|todos|todas';
        $yes = 's[ií]+|voy(?: a (?:ir|estar|asistir|poder(?: ir)?))?|vamos(?: a (?:ir|estar|asistir|poder(?: ir)?))?|iremos|ir[eé]|ah[ií] (?:voy a estar|vamos a estar|estar[eé]|estaremos)|cont[aá] conmigo|cuenten? conmigo|cuenten? con nosotros';
        $separator = '[\s,.!¡\p{So}\x{FE0F}\x{1F3FB}-\x{1F3FF}]';

        return (bool) preg_match("/^{$separator}*(?:(?:{$courtesy}){$separator}+)*(?:{$yes})(?:{$separator}+(?:{$courtesy}|{$yes}))*{$separator}*$/iu", $msgClean);
    }

    private static function isQuestion(string $msgClean): bool
    {
        return str_contains($msgClean, '?')
            || (bool) preg_match('/^(?:hola|buenas|disculp[aáe]n?|perd[oó]n)?[\s,.!]*(?:hasta cu[aá]ndo|cu[aá]ndo|d[oó]nde|a qu[eé] hora|qu[eé] (?:hora|d[ií]a)|c[oó]mo hay que|cu[aá]nt[oa]s)\b/iu', $msgClean);
    }

    // "Hasta cuándo hay tiempo de responder"
    private static function asksDeadline(string $msgClean): bool
    {
        return (bool) preg_match('/\bhasta (?:cu[aá]ndo|qu[eé] (?:d[ií]a|fecha))\b|\bfecha l[ií]mite\b|\bqu[eé] plazo\b|\bcu[aá]nto tiempo\b.*\b(?:responder|confirmar|contestar|avisar)\b/iu', $msgClean);
    }

    // "¿Tengo un válido para darle a alguien?", "¿puedo llevar a mi novia?", "¿para cuántas personas es?"
    private static function asksForPlaces(string $msgClean): bool
    {
        return (self::isQuestion($msgClean) || preg_match('/\b(?:puedo|podr[ií]a|podemos)\b/iu', $msgClean))
            && preg_match('/\bv[aá]lidos?\b|\bacompa[ñn]antes?\b|\blugares\b|\bcu[aá]nt[oa]s (?:personas|lugares|pases|podemos|somos)\b|\b(?:llevar|invitar|sumar|agregar) (?:a|un|una|otra|otro|alguien|m[aá]s)\b|\bir con\b|\bcon alguien\b|\balguien m[aá]s\b|\botra persona\b/iu', $msgClean);
    }

    /**
     * True when the text is only emojis/punctuation or a short courtesy/thanks acknowledgement
     * without real RSVP or dietary content (e.g. "¡Muchas gracias! 🙌", "Genial, nos vemos!").
     */
    private function isCourtesyOrEmojiOnly(string $text): bool
    {
        $stripped = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($text)) ?? '';
        $stripped = trim(preg_replace('/\s+/u', ' ', $stripped) ?? '');
        if ($stripped === '') {
            return true;
        }

        return (bool) preg_match(
            '/^(?:(?:hola+|buenas?|buen d[ií]a|buenas tardes|buenas noches|muchas gracias|much[ií]simas gracias|mil gracias|gracias+|gracias a vos|gracias a ustedes|genial|buen[ií]simo|perfecto|excelente|ok|okey|okay|dale|listo|b[aá]rbaro|s[uú]per|divino|hermoso|qu[eé] lindo|que lindo|qu[eé] emoci[oó]n|que emoci[oó]n|nos vemos|nos vemos ah[ií]|ah[ií] nos vemos|ah[ií] estaremos|un abrazo|abrazos|besos|saludos|bendiciones|felicidades|felicitaciones|am[eé]n|de nada|todo bien|b[aá]rbaro)\s*)+$/iu',
            $stripped
        );
    }

    /**
     * Validates that a string extracted for dietary_restrictions is genuine menu information
     * rather than a courtesy reply, emoji, question, or URL.
     */
    private function isValidDietaryText(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '' || !preg_match('/\p{L}{2,}/u', $clean)) {
            return false;
        }
        if (str_contains($clean, '?') || preg_match('#https?://#i', $clean)) {
            return false;
        }
        return !$this->isCourtesyOrEmojiOnly($clean);
    }


    // Compares the last 9 digits so 0981..., 981... and 595981... all match
    private function isAdminPhone(string $rawDigits): bool
    {
        $last9 = fn ($phone) => substr(preg_replace('/[^\d]/', '', (string) $phone), -9);
        $incoming = $last9($rawDigits);
        if (strlen($incoming) < 9) {
            return false;
        }

        $adminPhones = \App\Models\User::where('role', 'admin')->whereNotNull('phone')->pluck('phone')->all();
        if (env('ADMIN_WHATSAPP_PHONE')) {
            $adminPhones[] = env('ADMIN_WHATSAPP_PHONE');
        }

        foreach ($adminPhones as $phone) {
            if ($last9($phone) === $incoming) {
                return true;
            }
        }
        return false;
    }

    private function findGuestByPhone(string $rawDigits): ?Guest
    {
        // Use last 9 digits to match phone numbers regardless of country code (595, +54) or leading zeros
        $cleanPhone = strlen($rawDigits) >= 9 ? substr($rawDigits, -9) : $rawDigits;
        $last8 = strlen($rawDigits) >= 8 ? substr($rawDigits, -8) : $rawDigits;

        $candidates = Guest::with('event')
            ->where(function ($q) use ($rawDigits, $cleanPhone, $last8) {
                $q->where('phone', 'LIKE', "%{$cleanPhone}%")
                  ->orWhere('phone', 'LIKE', "%{$last8}%")
                  ->orWhere('phone', 'LIKE', "%{$rawDigits}%")
                  ->orWhereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') LIKE ?", ["%{$cleanPhone}%"])
                  // Another number of a shared invitation (couple / family): the same invitation
                  ->orWhere('alt_phones', 'LIKE', "%{$cleanPhone}%");
            })
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // Always prefer an active event over an already finished/archived one
        return $candidates->first(fn (Guest $g) => $g->event && $g->event->isActive())
            ?? $candidates->first();
    }

    /**
     * Contacto @lid desconocido: si el mensaje es un número de teléfono, se busca al invitado y se guarda
     * su LID; si no, se guarda el mensaje (ej: "1") para retomarlo y se le pide su número.
     * Devuelve el Guest vinculado o la respuesta JSON a enviar.
     */
    private function linkGuestByWhatsappLid(string $lid, string $message)
    {
        $phoneDigits = preg_replace('/[^\d]/', '', $message);
        $looksLikePhone = preg_match('/^[\d\s\+\-\(\)\.]+$/', $message) && strlen($phoneDigits) >= 9 && strlen($phoneDigits) <= 15; // 8 or less: an ID number, not a phone

        if ($looksLikePhone) {
            $guest = $this->findGuestByPhone($phoneDigits);
            if ($guest) {
                $guest->update(['whatsapp_lid' => $lid]);
                \Illuminate\Support\Facades\Log::info("[RSVP WhatsApp] LID {$lid} vinculado a {$guest->name} ({$guest->phone})");
                return $guest;
            }

            \Illuminate\Support\Facades\Log::warning("[RSVP WhatsApp] LID {$lid} envió un número que no está en la lista: {$phoneDigits}");
            return response()->json([
                'processed' => false,
                'reason' => 'LID phone not found',
                'reply' => "Mmm, no encontré ese número en la lista de invitados 🤔\n¿Me pasás el número exacto al que te llegó la invitación? (ej: *0981 123456*)\n\n🤖 _Asistente automático de confirmaciones._"
            ]);
        }

        \Illuminate\Support\Facades\Cache::put("wa_lid_pending:{$lid}", $message, now()->addDay());
        \Illuminate\Support\Facades\Log::info("[RSVP WhatsApp] LID desconocido {$lid}, se pide número de teléfono (mensaje guardado: '{$message}')");

        return response()->json([
            'processed' => false,
            'reason' => 'Unknown WhatsApp LID, asked for phone',
            'reply' => "¡Hola! 🤖 Soy el *asistente automático de confirmaciones*.\n\nWhatsApp ocultó tu número en este chat: para encontrar tu invitación, ¿me pasás tu *número de teléfono*? (el mismo al que te llegó la invitación, ej: *0981 123456*)"
        ]);
    }

    public function storeSongRequest(Request $request, $token)
    {
        $guest = \App\Models\Guest::where('token', $token)->firstOrFail();
        $event = $guest->event;
        $event->ensureDigitalInvitation();

        $validated = $request->validate([
            'song_title' => 'required|string|max:255',
            'artist' => 'nullable|string|max:255',
            'spotify_id' => 'nullable|string|max:100',
            'spotify_uri' => 'nullable|string|max:150',
            'image_url' => 'nullable|string|max:500',
            'external_url' => 'nullable|string|max:500',
            'note' => 'nullable|string|max:500',
        ]);

        $songRequest = null;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_song_requests')) {
                $songRequest = \App\Models\EventSongRequest::create([
                    'event_id' => $event->id,
                    'guest_id' => $guest->id,
                    'requester_name' => $guest->name,
                    'song_title' => $validated['song_title'],
                    'artist' => $validated['artist'] ?? null,
                    'spotify_id' => $validated['spotify_id'] ?? null,
                    'spotify_uri' => $validated['spotify_uri'] ?? null,
                    'image_url' => $validated['image_url'] ?? null,
                    'external_url' => $validated['external_url'] ?? null,
                    'note' => $validated['note'] ?? null,
                    'is_played' => false,
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Error creating song request: ' . $e->getMessage());
        }

        $guest->update([
            'song_suggestion' => trim(($validated['song_title'] ?? '') . ($validated['artist'] ? ' - ' . $validated['artist'] : '')),
        ]);

        return response()->json([
            'success' => true,
            'message' => '¡Canción sugerida al DJ con éxito! 🎧',
            'song_request' => $songRequest
        ]);
    }

    public function storePublicSongRequest(Request $request, $code)
    {
        $event = \App\Models\Event::findByPublicCodeOrFail($code);
        $event->ensureDigitalInvitation();

        $validated = $request->validate([
            'requester_name' => 'required|string|max:150',
            'song_title' => 'required|string|max:255',
            'artist' => 'nullable|string|max:255',
            'spotify_id' => 'nullable|string|max:100',
            'spotify_uri' => 'nullable|string|max:150',
            'image_url' => 'nullable|string|max:500',
            'external_url' => 'nullable|string|max:500',
            'note' => 'nullable|string|max:500',
        ]);

        $songRequest = null;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('event_song_requests')) {
                $songRequest = \App\Models\EventSongRequest::create([
                    'event_id' => $event->id,
                    'guest_id' => null,
                    'requester_name' => $validated['requester_name'],
                    'song_title' => $validated['song_title'],
                    'artist' => $validated['artist'] ?? null,
                    'spotify_id' => $validated['spotify_id'] ?? null,
                    'spotify_uri' => $validated['spotify_uri'] ?? null,
                    'image_url' => $validated['image_url'] ?? null,
                    'external_url' => $validated['external_url'] ?? null,
                    'note' => $validated['note'] ?? null,
                    'is_played' => false,
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Error creating public song request: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => '¡Canción sugerida al DJ con éxito! 🎧',
            'song_request' => $songRequest
        ]);
    }

    protected function ensureTriviaTable(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('event_trivia_responses')) {
            \Illuminate\Support\Facades\Schema::create('event_trivia_responses', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->id();
                $table->foreignId('event_id')->constrained()->cascadeOnDelete();
                $table->foreignId('guest_id')->nullable()->constrained()->nullOnDelete();
                $table->string('participant_name', 120);
                $table->integer('score')->default(0);
                $table->integer('total_questions')->default(0);
                $table->integer('time_taken_seconds')->nullable();
                $table->json('answers')->nullable();
                $table->timestamps();
                $table->index(['event_id', 'score']);
            });
        }
    }

    public function submitTrivia(Request $request, $token)
    {
        $guest = Guest::with('event')->where('token', $token)->firstOrFail();
        $event = $guest->event;
        $this->ensureTriviaTable();

        $validated = $request->validate([
            'participant_name' => 'nullable|string|max:120',
            'score' => 'required|integer|min:0',
            'total_questions' => 'required|integer|min:1',
            'answers' => 'nullable|array',
            'time_taken_seconds' => 'nullable|integer|min:0',
        ]);

        $name = trim($validated['participant_name'] ?? '') ?: ($guest->name ?: 'Invitado');

        // Update if existing for this guest, or create new
        $record = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->where('guest_id', $guest->id)
            ->first();

        if ($record) {
            // Keep the best score
            if ($validated['score'] >= $record->score) {
                $record->update([
                    'participant_name' => $name,
                    'score' => $validated['score'],
                    'total_questions' => $validated['total_questions'],
                    'answers' => $validated['answers'] ?? $record->answers,
                    'time_taken_seconds' => $validated['time_taken_seconds'] ?? $record->time_taken_seconds,
                ]);
            }
        } else {
            $record = \App\Models\EventTriviaResponse::create([
                'event_id' => $event->id,
                'guest_id' => $guest->id,
                'participant_name' => $name,
                'score' => $validated['score'],
                'total_questions' => $validated['total_questions'],
                'answers' => $validated['answers'] ?? null,
                'time_taken_seconds' => $validated['time_taken_seconds'] ?? null,
            ]);
        }

        $rank = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->where('score', '>', $record->score)
            ->count() + 1;

        $totalPlayers = \App\Models\EventTriviaResponse::where('event_id', $event->id)->count();

        $top = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->orderByDesc('score')
            ->orderBy('created_at')
            ->take(5)
            ->get(['id', 'participant_name', 'score', 'total_questions']);

        return response()->json([
            'success' => true,
            'message' => '¡Tu puntaje ha sido registrado en el ranking de la fiesta! 🏆',
            'record' => $record,
            'rank' => $rank,
            'total_players' => $totalPlayers,
            'top_leaderboard' => $top,
        ]);
    }

    public function submitPublicTrivia(Request $request, $code)
    {
        $event = \App\Models\Event::findByPublicCodeOrFail($code);
        $this->ensureTriviaTable();

        $validated = $request->validate([
            'participant_name' => 'required|string|max:120',
            'score' => 'required|integer|min:0',
            'total_questions' => 'required|integer|min:1',
            'answers' => 'nullable|array',
            'time_taken_seconds' => 'nullable|integer|min:0',
        ]);

        $name = trim($validated['participant_name']);

        // Check if there is already an entry for this name in this event
        $record = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->where('participant_name', $name)
            ->first();

        if ($record) {
            if ($validated['score'] >= $record->score) {
                $record->update([
                    'score' => $validated['score'],
                    'total_questions' => $validated['total_questions'],
                    'answers' => $validated['answers'] ?? $record->answers,
                    'time_taken_seconds' => $validated['time_taken_seconds'] ?? $record->time_taken_seconds,
                ]);
            }
        } else {
            $record = \App\Models\EventTriviaResponse::create([
                'event_id' => $event->id,
                'guest_id' => null,
                'participant_name' => $name,
                'score' => $validated['score'],
                'total_questions' => $validated['total_questions'],
                'answers' => $validated['answers'] ?? null,
                'time_taken_seconds' => $validated['time_taken_seconds'] ?? null,
            ]);
        }

        $rank = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->where('score', '>', $record->score)
            ->count() + 1;

        $totalPlayers = \App\Models\EventTriviaResponse::where('event_id', $event->id)->count();

        $top = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->orderByDesc('score')
            ->orderBy('created_at')
            ->take(5)
            ->get(['id', 'participant_name', 'score', 'total_questions']);

        return response()->json([
            'success' => true,
            'message' => '¡Tu puntaje ha sido registrado en el ranking de la fiesta! 🏆',
            'record' => $record,
            'rank' => $rank,
            'total_players' => $totalPlayers,
            'top_leaderboard' => $top,
        ]);
    }

    public function getTriviaLeaderboard($code)
    {
        $event = \App\Models\Event::findByPublicCodeOrFail($code);
        $this->ensureTriviaTable();

        $leaderboard = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->orderByDesc('score')
            ->orderBy('created_at')
            ->take(15)
            ->get(['id', 'participant_name', 'score', 'total_questions', 'created_at']);

        $totalPlayers = \App\Models\EventTriviaResponse::where('event_id', $event->id)->count();
        $perfectScores = \App\Models\EventTriviaResponse::where('event_id', $event->id)
            ->whereColumn('score', 'total_questions')
            ->count();

        return response()->json([
            'leaderboard' => $leaderboard,
            'total_players' => $totalPlayers,
            'perfect_scores' => $perfectScores,
        ]);
    }
}


