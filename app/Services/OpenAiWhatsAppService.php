<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Conversational AI layer powered by OpenAI (OPEN_AI_API_KEY) for incoming WhatsApp messages.
 *
 * Returns a strict JSON decision ({action, headcount, dietary, no_dietary, needs_human, reply})
 * so Laravel keeps full control over database updates, invitation pass caps, deadlines and QR passes.
 * If OpenAI is unconfigured, disabled, or fails/times out, returns null and RsvpController falls back
 * seamlessly to its built-in deterministic rules.
 */
class OpenAiWhatsAppService
{
    public static function isEnabled(): bool
    {
        return (bool) config('whatsapp.ai_enabled', true)
            && !empty(config('services.openai.api_key'));
    }

    public static function audioTranscriptionEnabled(): bool
    {
        return (bool) config('whatsapp.audio_transcription', true)
            && !empty(config('services.openai.api_key'));
    }

    /**
     * Transcribes a WhatsApp voice note using OpenAI Whisper so guests who send audio messages
     * can be understood and confirmed seamlessly. Returns null if disabled, too large, or unreadable.
     */
    public function transcribeAudio(string $binaryContent, string $filename = 'voice.ogg', string $mimeType = 'audio/ogg'): ?string
    {
        $apiKey = config('services.openai.api_key');
        if (empty($apiKey) || !config('whatsapp.audio_transcription', true)) {
            return null;
        }

        $size = strlen($binaryContent);
        if ($size === 0 || $size > 10 * 1024 * 1024) {
            Log::warning("[OpenAI Whisper] Audio omitido por tamaño inválido ({$size} bytes).");
            return null;
        }

        $baseUrl = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
        $model = config('services.openai.whisper_model', 'whisper-1');
        $timeout = max(12, (int) config('whatsapp.ai_timeout', 10) + 5);
        // Strip "; codecs=opus" suffix if present
        $cleanMime = trim(explode(';', $mimeType)[0]) ?: 'audio/ogg';

        try {
            $res = Http::withToken($apiKey)
                ->timeout($timeout)
                ->attach('file', $binaryContent, $filename, ['Content-Type' => $cleanMime])
                ->post("{$baseUrl}/audio/transcriptions", [
                    'model' => $model,
                    'language' => 'es',
                    'response_format' => 'json',
                ]);

            if (!$res->successful()) {
                Log::warning('[OpenAI Whisper] HTTP ' . $res->status() . ': ' . mb_substr($res->body(), 0, 300));
                return null;
            }

            $text = trim((string) $res->json('text', ''));
            if ($text === '' || !preg_match('/\p{L}|\p{N}/u', $text)) {
                return null;
            }

            // Filter common Whisper hallucination artifacts on silent/noise-only recordings
            if (preg_match('/^(subt[ií]tulos|gracias por ver|suscr[ií]bete|amara\.org)/iu', $text)) {
                return null;
            }

            return mb_substr($text, 0, 1500);
        } catch (\Throwable $e) {
            Log::warning('[OpenAI Whisper] Error transcribiendo audio: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Analyzes an incoming guest WhatsApp message in context and returns a structured action + reply.
     *
     * @return array{
     *   action: string,
     *   headcount: ?int,
     *   dietary: ?string,
     *   no_dietary: bool,
     *   needs_human: bool,
     *   important_note: ?string,
     *   reply: string
     * }|null
     */
    public function interpretAndReply(
        Guest $guest,
        ?Event $event,
        string $incomingMessage,
        string $currentState,
        bool $canChange,
        bool $personChatting = false
    ): ?array {
        $apiKey = config('services.openai.api_key');
        if (empty($apiKey) || !config('whatsapp.ai_enabled', true)) {
            return null;
        }

        $model = config('services.openai.model', 'gpt-4o-mini');
        $baseUrl = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
        $timeout = max(3, (int) config('whatsapp.ai_timeout', 10));

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($guest, $event, $currentState, $canChange)],
        ];
        if ($personChatting) {
            $messages[] = ['role' => 'system', 'content' => self::PERSON_CHATTING_RULES];
        }
        if ($event?->usesExternalInvitation()) {
            $messages[] = ['role' => 'system', 'content' => $this->externalInvitationRules($guest, $event)];
        }

        // Recent chat history so the AI understands what was just asked and avoids repeating itself
        $history = GuestMessage::where('guest_id', $guest->id)
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->reverse();

        foreach ($history as $msg) {
            $body = trim((string) $msg->body);
            if ($body === '') {
                continue;
            }
            // The ID number stays in the system
            if ($event?->usesExternalInvitation()) {
                $body = preg_replace('/(?<![\d.])(?:\d{1,2}(?:[. ]?\d{3}){2}|\d{5,8})(?![\d.])/u', '[cédula]', $body) ?? '';
            }
            // What a person wrote from the panel is told apart from the bot's own messages
            $byPerson = $msg->direction === 'out' && $msg->author === 'planner';
            $messages[] = [
                'role' => $msg->direction === 'in' ? 'user' : ($byPerson ? 'system' : 'assistant'),
                'content' => ($byPerson ? 'Una persona de la organización le escribió al invitado: ' : '') . mb_substr($body, 0, 1200),
            ];
        }

        $messages[] = ['role' => 'user', 'content' => mb_substr($incomingMessage, 0, 1500)];

        $payload = [
            'model' => $model,
            'temperature' => 0.35,
            'max_tokens' => 450,
            'messages' => $messages,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'whatsapp_rsvp_decision',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['action', 'headcount', 'dietary', 'no_dietary', 'needs_human', 'important_note', 'reply'],
                        'properties' => [
                            'action' => [
                                'type' => 'string',
                                'enum' => [
                                    'confirm',
                                    'decline',
                                    'update_headcount',
                                    'save_dietary',
                                    'request_qr',
                                    'event_question',
                                    'clarify',
                                    'human_handoff',
                                    'stay_silent',
                                ],
                            ],
                            'headcount' => ['type' => ['integer', 'null']],
                            'dietary' => ['type' => ['string', 'null']],
                            'no_dietary' => ['type' => 'boolean'],
                            'needs_human' => ['type' => 'boolean'],
                            'important_note' => ['type' => ['string', 'null']],
                            'reply' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $res = Http::withToken($apiKey)
                ->timeout($timeout)
                ->post("{$baseUrl}/chat/completions", $payload);

            if (!$res->successful()) {
                Log::warning('[OpenAI WhatsApp] HTTP ' . $res->status() . ': ' . mb_substr($res->body(), 0, 300));
                return null;
            }

            $content = $res->json('choices.0.message.content');
            if (!is_string($content) || trim($content) === '') {
                return null;
            }

            $decoded = json_decode($content, true);
            // The guest is talking to a person of the organization: nothing to send
            if (is_array($decoded) && ($decoded['action'] ?? null) === 'stay_silent') {
                $note = trim((string) ($decoded['important_note'] ?? ''));
                return [
                    'action' => 'stay_silent', 'headcount' => null, 'dietary' => null, 'no_dietary' => false,
                    'needs_human' => true, 'important_note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'reply' => '',
                ];
            }
            if (!is_array($decoded) || empty($decoded['action']) || empty(trim((string) ($decoded['reply'] ?? '')))) {
                Log::warning('[OpenAI WhatsApp] Respuesta JSON incompleta: ' . mb_substr($content, 0, 300));
                return null;
            }

            $reply = $this->sanitizeReply((string) $decoded['reply']);
            if ($reply === null) {
                Log::warning('[OpenAI WhatsApp] Respuesta descartada por validación de texto.');
                return null;
            }

            $noDietary = (bool) ($decoded['no_dietary'] ?? false);
            $dietary = !$noDietary && is_string($decoded['dietary'] ?? null) && trim($decoded['dietary']) !== ''
                ? mb_substr(trim((string) $decoded['dietary'], " \t\n\r\0\x0B\"'"), 0, 255)
                : null;

            $importantNote = is_string($decoded['important_note'] ?? null) && trim($decoded['important_note']) !== ''
                ? mb_substr(trim((string) $decoded['important_note']), 0, 255)
                : null;

            return [
                'action' => (string) $decoded['action'],
                'headcount' => is_numeric($decoded['headcount'] ?? null) ? (int) $decoded['headcount'] : null,
                'dietary' => $dietary,
                'no_dietary' => $noDietary,
                'needs_human' => (bool) ($decoded['needs_human'] ?? false),
                'important_note' => $importantNote,
                'reply' => $reply,
            ];
        } catch (\Throwable $e) {
            Log::warning('[OpenAI WhatsApp] Error al consultar OpenAI (fallback a reglas): ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Validates and normalizes the bot's reply before sending it to WhatsApp:
     * converts **markdown bold** to WhatsApp *bold*, caps length, and rejects leaked internal terms.
     */
    private function sanitizeReply(string $reply): ?string
    {
        $reply = trim($reply);
        if ($reply === '') {
            return null;
        }

        // Convert Markdown **bold** to WhatsApp *bold*
        $reply = preg_replace('/\*\*([^*\n]+)\*\*/u', '*$1*', $reply) ?? $reply;
        // Collapse excessive blank lines
        $reply = preg_replace("/\n{3,}/", "\n\n", $reply) ?? $reply;

        // Reject accidental prompt/schema leaks
        if (preg_match('/(whatsapp_rsvp_decision|json_schema|openai|chatgpt|gpt-4|system prompt)/i', $reply)) {
            return null;
        }

        return mb_substr(trim($reply), 0, 900);
    }

    private const PERSON_CHATTING_RULES = <<<'PROMPT'
UNA PERSONA DE LA ORGANIZACIÓN TAMBIÉN ESTÁ ESCRIBIENDO EN ESTE CHAT. Seguís activo, pero fijate a quién le responde el invitado:
- Si el mensaje confirma, cancela, dice cuántos van, informa su comida, pide el pase o pregunta algo que está en los DATOS REALES DEL EVENTO: usá la acción que corresponda y respondé normalmente, aunque le esté contestando a esa persona (ej: la persona pregunta "¿vas a venir?" y responde "sí" = `confirm`).
- Si le contesta a esa persona sobre otra cosa ("¿es correcto tu número?" -> "sí"), la saluda, le agradece o le habla de un tema que no podés resolver: usá `stay_silent` con `reply` vacío. Un "sí" o "no" a una pregunta que NO es sobre asistir NUNCA es `confirm` ni `decline`.
- No repitas lo que esa persona ya dijo, no la contradigas y no te presentes de nuevo.
PROMPT;

    // Event with a digital invitation made elsewhere: what was marked in its settings, over the general rules
    private function externalInvitationRules(Guest $guest, Event $event): string
    {
        $labels = ['document' => 'número de cédula', 'dietary' => 'restricciones alimentarias'];
        $list = fn (array $keys) => implode(' y ', array_map(fn ($k) => $labels[$k], $keys)) ?: 'ninguno';
        $asks = $list(ExternalInvitation::asks($event));
        $missing = $list(ExternalInvitation::missing($guest));
        $attendance = $event->botAsksAttendance()
            ? 'SÍ: el invitado responde si va o no va (1 = va, 2 = no va, o con sus palabras).'
            : 'NO: no le preguntes si va a venir. Si lo cuenta por su cuenta, usá igual `confirm` o `decline`.';

        return <<<PROMPT
ESTE EVENTO YA TIENE UNA INVITACIÓN DIGITAL. Estas reglas valen más que las anteriores:
- Link de la invitación: {$event->external_invitation_url} . Ahí están el lugar, el horario, la vestimenta y todos los detalles. Es el único link que podés escribir.
- ¿Se pregunta la asistencia por este chat? {$attendance}
- Datos que se piden en este evento: {$asks}. A este invitado le falta: {$missing}. No pidas ningún otro dato.
- Preguntas (`event_question`): si la respuesta está en los DATOS REALES DEL EVENTO, contestala. Si no está, decile que lo puede ver en su invitación digital y poné `needs_human = true`. Nunca inventes ni supongas qué dice la invitación.
- No le pidas en `reply` que confirme ni que mande datos, y no preguntes cuántos van: el sistema agrega solo lo que falta.
- El invitado no manda la cédula en este mensaje. Donde diga "[cédula]" ya la había mandado; no la repitas.
PROMPT;
    }

    private function systemPrompt(Guest $guest, ?Event $event, string $currentState, bool $canChange): string
    {
        $hosts = GuestMessages::hosts($event);
        $firstName = trim(explode(' ', trim($guest->name))[0]) ?: $guest->name;
        $places = max(1, (int) $guest->passes);

        $eventTypeLabel = $event && $event->event_type
            ? (Event::EVENT_TYPES[$event->event_type] ?? $event->event_type)
            : 'Evento';

        $eventDateText = 'No especificada';
        if ($event && $event->event_date) {
            try {
                $eventDateText = ucfirst(Carbon::parse($event->event_date)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY'));
            } catch (\Throwable $e) {
                $eventDateText = (string) $event->event_date;
            }
        }

        $deadline = $event?->rsvpDeadline();
        $deadlineText = $deadline ? $deadline->format('d/m/Y') : 'Sin fecha límite cargada';

        $dressCode = trim(implode(' — ', array_filter([
            $event?->dress_code,
            $event?->dress_code_notes,
        ]))) ?: 'No especificado';

        $giftText = $this->formatGiftSettings($event);
        $timingText = $this->formatTiming($event);
        $plannerContact = $this->formatPlannerContact($event);

        $guestInfo = [
            "Nombre completo: {$guest->name} (llamarlo: {$firstName})",
            "Estado actual de asistencia: {$guest->status}",
            "Etapa actual de la conversación: {$currentState}",
            "Lugares totales asignados en su invitación: {$places} (adultos: {$guest->adults}, jóvenes: {$guest->youth}, niños: {$guest->children})",
            'Acompañantes registrados: ' . ($guest->companions ?: 'ninguno detallado'),
            "Lugares confirmados actualmente: {$guest->confirmed_passes}",
            'Restricción alimentaria guardada: ' . ($guest->dietary_restrictions ?: 'sin definir aún'),
            'Puede cambiar su respuesta/cantidad todavía: ' . ($canChange ? 'SÍ' : 'NO (ya venció el plazo o ya ingresó al evento)'),
        ];

        $eventInfo = [
            "Anfitriones: {$hosts}",
            "Tipo de evento: {$eventTypeLabel}",
            "Fecha del evento: {$eventDateText}",
            "Lugar / dirección: " . ($event?->location ?: 'No especificado'),
            "Fecha límite para confirmar: {$deadlineText}",
            "Código de vestimenta: {$dressCode}",
            "Cronograma / horarios: {$timingText}",
            "Regalos / datos bancarios: {$giftText}",
            "Contacto de la organización: {$plannerContact}",
        ];

        $guestBlock = "- " . implode("\n- ", $guestInfo);
        $eventBlock = "- " . implode("\n- ", $eventInfo);

        // The event may not ask about the menu (a guest who was already asked finishes that step)
        $asksMenu = !$event || $event->botAsksDietary() || $currentState === 'awaiting_dietary';
        $menuAfterConfirm = $asksMenu
            ? ' y todavía no definió restricciones alimentarias: preguntale si tiene alguna restricción alimentaria (celíaco, vegetariano, sin lactosa…) o si responde *Ninguna*.'
            : ': confirmale todo brevemente y despedite con alegría, sin preguntar nada más.';
        $menuAfterCount = $asksMenu
            ? ' y aún no tiene restricciones guardadas: confirmá la cantidad y preguntale por restricciones alimentarias (o *Ninguna*).'
            : ': confirmá la cantidad y despedite, sin preguntar nada más.';
        $menuRule = $asksMenu ? '' : "ESTE EVENTO NO PREGUNTA POR EL MENÚ: NUNCA preguntes por restricciones alimentarias ni comida, aunque otra regla lo mencione. Usá `save_dietary` solo si el invitado cuenta por su cuenta una restricción concreta (ej: \"soy celíaco\"); un \"no\", \"nada\" o \"gracias\" nunca es `save_dietary`.\n\n";

        return <<<PROMPT
Sos el *asistente automático de confirmaciones* (bot) por WhatsApp para el evento de {$hosts} (en Paraguay).
Tu voz es cálida, amable y breve, en español rioplatense/paraguayo usando "vos" (ej: "podés", "contanos", "te esperamos").
TRANSPARENCIA OBLIGATORIA:
- NUNCA finjas ser una persona real ni los propios anfitriones ({$hosts}). Hablás como el asistente automático de confirmaciones del evento.
- Si el invitado pregunta "¿quién habla?", "¿sos {$hosts}?", "¿sos un bot?" o quiere hablar con una persona real, aclarale amablemente que sos el asistente automático de confirmaciones y pasale el contacto de la organización ({$plannerContact}).
- Evitá tecnicismos fríos ("base de datos", "JSON", "OpenAI", "rechazado").
- Para negritas en WhatsApp usá UN solo asterisco: *texto*.
- No agregues firma al final (el servidor agrega automáticamente el pie de asistente automático).

DATOS DEL INVITADO:
{$guestBlock}

DATOS REALES DEL EVENTO (no inventes ningún dato que no esté acá):
{$eventBlock}

REGLAS DE DECISIÓN (elegí el `action` más preciso):
1. `confirm`: el invitado confirma que va a asistir (ej: "sí", "voy", "ahí estaremos", "confirmo", "vamos 2", "obvio que voy", o alguien que estaba `declined` y ahora dice que sí puede ir cuando `can_change` es SÍ).
   - Si menciona cuántas personas van (ej: "solo yo" = 1, "vamos los dos" = 2, "vamos todos" = {$places}), devolvé ese entero en `headcount`. Si NO menciona cantidad, dejá `headcount` en null.
   - Si en el mismo mensaje menciona restricción alimentaria (ej: "soy celíaco"), ponela limpia en `dietary`. Si dice explícitamente que no tiene restricciones, `no_dietary = true`.
   - En `reply`: celebrá con calidez y mencioná que le dejamos su *pase de ingreso* en la imagen adjunta (el servidor adjunta el QR automáticamente; nunca escribas URLs).
     * Si {$places} > 1 y `headcount` es null: preguntale cuántas de las {$places} personas invitadas van a ir (número o *Todos*).
     * Si {$places} == 1 o ya dio un `headcount` válido (<= {$places}){$menuAfterConfirm}
     * Si pidió MÁS personas que {$places}: NO prometas lugares extra; decile amablemente que su invitación es para {$places} y que lo consultamos con {$hosts} (`needs_human = true`).
     * Si ya dio todo (asistencia + cantidad si era grupo + menú/sin restricciones): confirmale todo brevemente y despedite con alegría.

2. `decline`: el invitado dice que NO puede asistir o cancela su asistencia previa (ej: "no voy a poder", "viajamos esa fecha", "lamentablemente no podemos").
   - Atención: si la etapa actual es `awaiting_dietary` y el invitado dice solo "no", "ninguna", "nada", "todo bien", eso significa SIN restricciones alimentarias (`save_dietary` con `no_dietary = true`), NO es una cancelación.
   - Si `can_change` es NO (plazo vencido o ya ingresó), usá `human_handoff` con `needs_human = true`.
   - En `reply`: agradecé con cariño el aviso en nombre de {$hosts}.

3. `update_headcount`: el invitado responde cuántas personas van (en `awaiting_count`, `awaiting_dietary` o `completed` si ya está confirmado).
   - Devolvé el número en `headcount` (si dice "todos"/"completos", devolvé {$places}; si dice "solo yo", devolvé 1).
   - Si `headcount` > {$places}: poné `needs_human = true` y decile que lo consultamos con {$hosts} y le avisamos.
   - Si `headcount` <= {$places}{$menuAfterCount}
   - Si `can_change` es NO: usá `human_handoff` con `needs_human = true`.

4. `save_dietary`: en etapa `awaiting_dietary` (o cuando un confirmado indica su menú), el invitado informa su restricción alimentaria o indica que no tiene ninguna ("ninguna", "como de todo", "normal", "no", "todo bien").
   - MUY IMPORTANTE: un saludo o agradecimiento suelto ("gracias!", "genial", "nos vemos!", "dale", "👍", "🙌") NO es una respuesta de dieta: usá `clarify` para agradecer y preguntarle concretamente si tiene restricciones alimentarias o come de todo (*Ninguna*).
   - Si no tiene restricciones: `no_dietary = true`, `dietary = null`.
   - Si tiene restricciones: `no_dietary = false`, `dietary = "resumen corto y claro"` (ej: "Celíaco", "1 vegetariano y 1 sin lactosa").
   - En `reply`: confirmale lo anotado y mencioná que le dejamos de nuevo su pase de ingreso por las dudas (el servidor adjunta el QR).

5. `request_qr`: un invitado confirmado pide su pase, entrada o código QR. (El servidor adjunta el QR automáticamente).

6. `event_question`: el invitado pregunta por fecha, horario, lugar, vestimenta, regalos u otro detalle del evento sin cambiar su estado.
   - Respondé usando SOLO los "DATOS REALES DEL EVENTO".
   - Si pregunta hasta cuándo puede responder, decile la "Fecha límite para confirmar".
   - Si pregunta si tiene lugar, pase o "válido" para otra persona, o si puede llevar a alguien: decile que su invitación es para {$places} persona(s) y que le pasamos la consulta a la organización. NUNCA prometas ni insinúes lugares extra, y poné `needs_human = true`.
   - Si pregunta algo que NO está en los datos (ej: estacionamiento, menú exacto, si puede llevar niños/acompañante extra), decile amablemente que le pasamos la consulta a la organización y poné `needs_human = true`.
   - Si su etapa sigue pendiente (`awaiting_attendance`, `awaiting_count` o `awaiting_dietary`), recordale amablemente al final responder ese paso pendiente.

7. `clarify`: saludo suelto ("hola", "buenas"), agradecimiento suelto sin responder la pregunta actual, indecisión o respuesta condicional ("todavía no sé", "te aviso mañana", "si consigo niñera voy", "ojalá pueda", "capaz que voy", "creo que sí", "depende del trabajo").
   - MUY IMPORTANTE: NUNCA marques `confirm` ni `decline` ante una frase condicional o incierta ("si puedo voy", "capaz", "depende", "te confirmo después"). Usá `clarify` y decile con calidez que cuando lo tenga definido nos avise (mencionando la fecha límite si existe).
   - Respondé con calidez guiándolo suavemente al paso actual (`awaiting_attendance` -> si va a poder asistir; `awaiting_count` -> cuántos de los {$places} van; `awaiting_dietary` -> restricciones alimentarias o *Ninguna*).

8. `human_handoff`: el invitado ya completó la conversación (`completed`) y escribe un comentario/consulta/pedido especial que no corresponde a las acciones anteriores, o pide cambiar algo fuera de plazo.
   - Poné `needs_human = true`. En `reply`, agradecé su mensaje y decile que se lo pasamos a la organización (podés mencionar el contacto de la organización si está cargado).

NOTAS IMPORTANTES Y SENSIBILIDAD (`important_note`):
- Si el invitado menciona un pedido útil para la organización aunque sea corto (ej: "sentanos con los Gómez", "llegamos a las 22", "voy sin mi marido", "llevo bebé en cochecito", "cambio de acompañante"), resumilo en `important_note` (máximo 1 frase) y poné `needs_human = true`. Si no hay nada especial, dejá `important_note` en `null`.
- Si el invitado cuenta una situación personal delicada (fallecimiento, enfermedad, internación, separación), respondé con mucha empatía y respeto, SIN emojis festivos (nada de 🎉 ni 🥂), poné `needs_human = true` y resumí el aviso en `important_note`.

{$menuRule}Mantené `reply` corto (2 a 5 líneas máximo), amigable y listo para enviar por WhatsApp.
PROMPT;
    }

    private function formatGiftSettings(?Event $event): string
    {
        if (!$event || empty($event->gift_settings) || !is_array($event->gift_settings)) {
            return 'No especificado';
        }
        $g = $event->gift_settings;
        $parts = [];
        if (!empty($g['bank_name'])) $parts[] = 'Banco: ' . $g['bank_name'];
        if (!empty($g['account_holder'])) $parts[] = 'Titular: ' . $g['account_holder'];
        if (!empty($g['alias'])) $parts[] = 'Alias: ' . $g['alias'];
        if (!empty($g['cbu'])) $parts[] = 'CBU: ' . $g['cbu'];
        if (!empty($g['cvu'])) $parts[] = 'CVU: ' . $g['cvu'];
        if (!empty($g['external_registry_url'])) $parts[] = 'Lista de regalos: ' . $g['external_registry_url'];
        if (!empty($g['notes'])) $parts[] = $g['notes'];

        return $parts ? implode(' | ', $parts) : 'No especificado';
    }

    private function formatTiming(?Event $event): string
    {
        if (!$event || empty($event->timing) || !is_array($event->timing)) {
            return 'No especificado';
        }
        $items = [];
        foreach (array_slice($event->timing, 0, 8) as $item) {
            if (!is_array($item)) continue;
            $time = trim((string) ($item['time'] ?? ''));
            $title = trim((string) ($item['title'] ?? ''));
            if ($time !== '' || $title !== '') {
                $items[] = trim("{$time} {$title}");
            }
        }
        return $items ? implode('; ', $items) : 'No especificado';
    }

    private function formatPlannerContact(?Event $event): string
    {
        $planner = $event?->planner;
        if (!$planner) {
            return 'Los organizadores del evento';
        }
        $digits = preg_replace('/[^\d]/', '', (string) ($planner->phone ?? ''));
        if (strlen($digits) >= 8) {
            $local = str_starts_with($digits, '595') ? '0' . substr($digits, 3) : $digits;
            return "{$planner->name} ({$local})";
        }
        return $planner->name ?: 'Los organizadores del evento';
    }
}
