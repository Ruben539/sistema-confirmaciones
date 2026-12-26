<?php

namespace App\Services;

use App\Models\Guest;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Every outgoing WhatsApp message goes through here. Two numbers can work at the same time:
 *  - "baileys": our Node bot (POST to WHATSAPP_BOT_URL). Free, but writing first is what gets numbers
 *               banned, so invitations through it have a small daily quota.
 *  - "cloud":   the official WhatsApp Cloud API. Free text only inside the 24 h after the person last
 *               wrote to us; otherwise an approved template (invitation, reminder, pass or notice).
 * Each guest talks to one number (guests.whatsapp_channel) and everything else goes through it.
 *
 * Result: ['ok' => bool, 'retry' => bool (safe to try again later), 'uncertain' => bool (may have been
 * sent anyway: don't retry, it would duplicate), 'retry_after' => seconds, 'error' => string].
 */
class WhatsAppGateway
{
    // Payload of the "Ver invitación" button of the greeting template
    public const VIEW_INVITATION = 'VER_INVITACION';

    public static function automationEnabled(): bool
    {
        return (bool) config('whatsapp.automation', true);
    }

    private static function automationOff(): array
    {
        return ['ok' => false, 'retry' => false, 'disabled' => true, 'error' => 'Los envíos automáticos de WhatsApp están desactivados (solo el módulo WhatsApp del panel).'];
    }

    // Default channel (planner / admin notices, guests not contacted yet)
    public static function defaultChannel(): string
    {
        return config('whatsapp.driver') === 'cloud' && self::cloudConfigured() ? 'cloud' : 'baileys';
    }

    public static function cloudConfigured(): bool
    {
        return config('whatsapp.cloud.enabled', true)
            && !empty(config('whatsapp.cloud.phone_number_id'))
            && !empty(config('whatsapp.cloud.token'));
    }

    // The number a guest talks to (the one that invited them or that they wrote to last)
    public static function channelFor(?Guest $guest): string
    {
        $channel = $guest?->whatsapp_channel;
        if ($channel === 'cloud' && !self::cloudConfigured()) {
            return 'baileys';
        }
        return in_array($channel, ['baileys', 'cloud'], true) ? $channel : self::defaultChannel();
    }

    /**
     * Channel for writing first to a guest (invitation / reminder). A guest who already talks to a number
     * keeps it. Otherwise by the event: "baileys", "cloud" or "auto" (the bot up to its safe daily quota,
     * then the official API).
     */
    public static function channelForInvitation(Guest $guest): string
    {
        $mode = $guest->event?->whatsapp_channel ?: 'auto';
        if ($guest->whatsapp_channel && ($guest->whatsapp_channel !== 'cloud' || self::cloudConfigured())) {
            // Talks to the official number but it can't send invitations now: in "auto" events the bot writes
            $officialDown = $guest->whatsapp_channel === 'cloud' && $mode === 'auto' && !self::cloudInvitationsAvailable();
            // Talks to the bot but the bot can't write first now (daily quota used, 0 to protect the number, or
            // it just failed to send): the official API writes instead, so reminders don't wait forever. Not in "bot only" events.
            $botFull = $guest->whatsapp_channel === 'baileys' && $mode !== 'baileys'
                && (self::baileysQuotaLeft() === 0 || self::botDown()) && self::cloudInvitationsAvailable();
            if (!$officialDown && !$botFull) {
                return $guest->whatsapp_channel;
            }
        }
        // "Solo el WhatsApp oficial" was chosen on purpose: it never switches to the bot
        if ($mode === 'cloud' && self::cloudConfigured()) {
            return 'cloud';
        }
        if ($mode === 'baileys' || !self::cloudInvitationsAvailable()) {
            return 'baileys';
        }
        return self::baileysQuotaLeft() > 0 && !self::botDown() ? 'baileys' : 'cloud';
    }

    private const CLOUD_DOWN_KEY = 'wa:cloud:invitations_down';

    /**
     * The official API can send invitations: credentials and the invitation template set, and no setup
     * error from Meta in the last hour (template missing / not approved / paused, invalid token...).
     * Free text inside the 24 h window doesn't need a template: for that cloudConfigured() is enough.
     */
    public static function cloudInvitationsAvailable(): bool
    {
        return self::cloudConfigured()
            && !Cache::has(self::CLOUD_DOWN_KEY)
            && WhatsAppTemplates::resolve('invitation') !== null;
    }

    // Why the official API is not sending invitations (null when it is)
    public static function cloudInvitationsError(): ?string
    {
        if (!self::cloudConfigured()) {
            return null;
        }
        if ($down = Cache::get(self::CLOUD_DOWN_KEY)) {
            return $down;
        }
        return WhatsAppTemplates::resolve('invitation') === null ? 'Plantilla de WhatsApp no configurada' : null;
    }

    /**
     * A failure of the official API caused by its setup, not by the guest's number: the same error would
     * come for every guest. Meta codes: 132000/132012 template parameters, 132001 template doesn't exist in
     * that language, 132005/132007 template text, 132015/132016 template paused/disabled, 190 invalid or
     * expired token, 10/200 missing permission, 131031 account locked.
     */
    public static function cloudSetupError(array $result): bool
    {
        if (!empty($result['ok'])) {
            return false;
        }
        $error = (string) ($result['error'] ?? '');
        if (str_contains($error, 'Plantilla de WhatsApp no configurada') || str_contains($error, 'Faltan WHATSAPP_CLOUD_')) {
            return true;
        }
        return in_array((int) ($result['code'] ?? 0), [132000, 132001, 132005, 132007, 132012, 132015, 132016, 190, 10, 200, 131031], true);
    }

    // Stops using the official API for invitations for an hour (then it is tried again: maybe it was fixed)
    public static function markCloudInvitationsDown(string $error): void
    {
        if (!Cache::has(self::CLOUD_DOWN_KEY)) {
            Log::warning("[WhatsApp Cloud] No se pueden enviar invitaciones por el WhatsApp oficial ({$error}): por una hora se usa el bot.");
        }
        Cache::put(self::CLOUD_DOWN_KEY, mb_substr($error, 0, 255), now()->addHour());
    }

    private const BOT_DOWN_KEY = 'wa:baileys:down';

    // The bot failed to send a moment ago (disconnected, or WhatsApp rejects its messages)
    public static function botDown(): bool
    {
        return Cache::has(self::BOT_DOWN_KEY);
    }

    /**
     * The bot failed and surely sent nothing, and the official API can write to this guest instead. Not in
     * "bot only" events, nor after a timeout (it may have been sent: the guest would get it twice).
     */
    public static function officialCanReplaceBot(Guest $guest, array $result): bool
    {
        return empty($result['ok']) && !empty($result['retry']) && empty($result['uncertain'])
            && ($guest->event?->whatsapp_channel ?: 'auto') !== 'baileys'
            && self::cloudInvitationsAvailable();
    }

    // Invitations and reminders go through the official API for half an hour (then the bot is tried again).
    // A failed send doesn't use the bot's quota, so without this the bot would be chosen again forever.
    public static function markBotDown(string $error): void
    {
        if (!self::botDown()) {
            Log::warning("[WhatsApp Bot] No pudo enviar ({$error}): por media hora se usa el WhatsApp oficial.");
        }
        Cache::put(self::BOT_DOWN_KEY, true, now()->addMinutes(30));
    }

    // Invitations / reminders the bot can still send today (shared by all events: it is one number)
    public static function baileysQuotaLeft(): int
    {
        return max(0, (int) config('whatsapp.baileys_daily_limit', 30) - (int) Cache::get(self::baileysQuotaKey(), 0));
    }

    public static function countBaileysColdSend(): void
    {
        Cache::add(self::baileysQuotaKey(), 0, now()->addDays(2));
        Cache::increment(self::baileysQuotaKey());
    }

    private static function baileysQuotaKey(): string
    {
        return 'wa:baileys:cold:' . now()->format('Ymd');
    }

    // The person wrote to us in the last 24 h: free text is allowed (set by the Cloud webhook)
    public static function markInbound(string $phone): void
    {
        Cache::put('wa:in:' . self::digits($phone), now()->timestamp, now()->addHours(23));
    }

    public static function inWindow(string $phone): bool
    {
        return Cache::has('wa:in:' . self::digits($phone));
    }

    /**
     * Free text (with an optional image: URL or local file). Cloud: outside the 24 h window it goes as the
     * "notice" template ("Hola {{1}} 👋 ... {{2}}"), unless $opts['outside_window'] === 'fail'.
     * $opts: channel ("baileys" / "cloud", default: WHATSAPP_DRIVER), name (for the notice greeting),
     * session_id (Baileys), timeout.
     */
    public static function sendText(string $phone, string $text, ?string $media = null, array $opts = []): array
    {
        // Only a message written by hand ($opts['manual']) goes out while the automation is off
        if (!self::automationEnabled() && empty($opts['manual'])) {
            return self::automationOff();
        }
        $phone = self::digits($phone);
        $channel = $opts['channel'] ?? self::defaultChannel();
        if ($channel !== 'cloud') {
            return self::baileys(array_filter([
                'phone' => $phone,
                'message' => $text,
                'mediaUrl' => $media,
                'session_id' => $opts['session_id'] ?? null,
            ]), $opts['timeout'] ?? 15);
        }

        if (self::inWindow($phone)) {
            return $media ? self::cloudImage($phone, $media, $text) : self::cloudText($phone, $text);
        }
        if (($opts['outside_window'] ?? 'template') === 'fail') {
            return ['ok' => false, 'retry' => false, 'error' => 'window_closed'];
        }

        return self::template($phone, 'notice', [
            'nombre' => ($opts['name'] ?? '') ?: 'qué tal',
            'mensaje' => $text,
        ]);
    }

    /**
     * Invitation or reminder to a guest. Baileys: the text built from the event's message. Cloud: approved
     * templates (invitation = greeting + "Ver invitación"; reminder with "Sí, voy" / "No voy a poder").
     */
    public static function sendInvitation(Guest $guest, string $mode, string $text, ?string $media, ?string $sessionId = null, ?string $channel = null, bool $edited = false): array
    {
        if (!self::automationEnabled()) {
            return self::automationOff();
        }
        $channel = $channel ?: self::channelForInvitation($guest);
        if ($channel !== 'cloud') {
            return self::sendText($guest->phone, $text, $media, ['channel' => 'baileys', 'session_id' => $sessionId]);
        }

        $event = $guest->event;
        $hosts = GuestMessages::hosts($event);
        $buttons = ['1', '2'];

        // Digital invitation made elsewhere: the usual template with "Sí" / "No", with the link next to the place. If
        // the event doesn't ask for the attendance (or only data is missing, or the text was edited: $edited), the text
        // as it is or, outside the 24 h window, inside the "notice" template (which already says hello).
        if ($event?->usesExternalInvitation()) {
            if (ExternalInvitation::usesButtons($guest, $mode, $edited ? $text : null)) {
                return self::template($guest->phone, 'invitation', ExternalInvitation::buttonParams($guest, $mode), null, $buttons);
            }
            return self::sendText($guest->phone, self::inWindow((string) $guest->phone) ? $text : LocationNotice::withoutGreeting($text), $media, [
                'channel' => 'cloud',
                'name' => self::firstName($guest),
            ]);
        }

        if ($mode === 'reminder') {
            return self::template($guest->phone, 'reminder', self::reminderParams($guest), null, $buttons);
        }

        // Event with a digital invitation: the guest's own page in a "Visitar sitio web" button, no need to tap
        // "Ver invitación" first. Without that template, the greeting below (the bot answers with the link).
        // A template with an image header gets the event's flyer; without a flyer that template can't go.
        $linkTemplate = $event && $event->hasDigitalInvitation() && $guest->token ? WhatsAppTemplates::resolve('invitation_link') : null;
        if ($linkTemplate && (!$linkTemplate['image'] || $media)) {
            $sent = self::template($guest->phone, 'invitation_link', [
                'nombre' => self::firstName($guest),
                'anfitriones' => $hosts,
            ], $linkTemplate['image'] ? $media : null, [], $guest->token);
            if (empty($sent['media_failed'])) {
                return $sent;
            }
        }

        // Event with a cover photo (and confirmed by the bot, not on a digital invitation page): the photo and the
        // event's details in the first message, with "Sí, voy" / "No voy a poder". If the photo can't be uploaded,
        // the plain greeting below goes instead.
        if ($media && $event && !$event->hasDigitalInvitation() && WhatsAppTemplates::resolve('invitation_image')) {
            $places = max(1, (int) $guest->passes);
            $sent = self::template($guest->phone, 'invitation_image', [
                'nombre' => self::firstName($guest),
                'anfitriones' => $hosts,
                'fecha' => $event->event_date ? Carbon::parse($event->event_date)->locale('es')->isoFormat('dddd D [de] MMMM') : 'Por confirmar',
                'lugar' => $event->location ?: 'Por confirmar',
                'lugares' => $places === 1 ? '1 persona' : "{$places} personas",
            ], $media, $buttons);
            if (empty($sent['media_failed'])) {
                return $sent;
            }
        }

        // Invitation with the event's details and two buttons: "Sí" confirms ("1") and "No" declines ("2"), like
        // answering the bot. Digital invitation (confirmed on its web page, the bot doesn't confirm): "Sí" answers
        // with the guest's link instead (until the "invitacion_digital" template with its link button is approved).
        $places = max(1, (int) $guest->passes);
        $date = $event?->event_date ? Carbon::parse($event->event_date)->locale('es')->isoFormat('dddd D [de] MMMM') : null;
        $invite = $hosts . (GuestMessages::isPlural($hosts) ? ' te invitan' : ' te invita') . ' a su celebración'
            . ($date ? " el {$date}" : '') . ' ✨';
        $location = trim((string) ($event?->location ?? ''));
        return self::template($guest->phone, 'invitation', [
            'nombre' => self::firstName($guest),
            'invitacion' => $invite,
            'lugar' => $location !== '' ? $location : 'Por confirmar',
            'lugares' => $places === 1 ? '1 persona' : "{$places} personas",
        ], null, $event?->hasDigitalInvitation() ? [self::VIEW_INVITATION, '2'] : $buttons);
    }

    // Values of the reminder template ({{nombre}}, {{anfitriones}}, {{fecha_limite}}), also for its preview
    public static function reminderParams(Guest $guest): array
    {
        $deadline = $guest->event?->rsvpDeadline();
        return [
            'nombre' => self::firstName($guest),
            'anfitriones' => GuestMessages::hosts($guest->event),
            'fecha_limite' => $deadline ? $deadline->locale('es')->isoFormat('D [de] MMMM') : 'la fecha indicada',
        ];
    }

    public static function guestFirstName(Guest $guest): string
    {
        return self::firstName($guest);
    }

    // Entry pass (QR image). Cloud outside the 24 h window: the "pass" template with the QR as header
    public static function sendPass(Guest $guest, string $text, string $qrUrl, ?string $sessionId = null): array
    {
        if (!self::automationEnabled()) {
            return self::automationOff();
        }
        $channel = self::channelFor($guest);
        if ($channel !== 'cloud' || self::inWindow($guest->phone)) {
            return self::sendText($guest->phone, $text, $qrUrl, ['channel' => $channel, 'session_id' => $sessionId, 'timeout' => 10]);
        }

        $people = $guest->groupSize();
        return self::template($guest->phone, 'pass', [
            'nombre' => self::firstName($guest),
            'anfitriones' => GuestMessages::hosts($guest->event),
            'personas' => $people === 1 ? '1 persona' : "{$people} personas",
        ], $qrUrl);
    }

    /**
     * A person opened the guest's chat in the panel: their messages get the blue ticks in WhatsApp now (not
     * when the bot received them). Bot only; never blocks the panel if the bot doesn't answer.
     */
    public static function markChatRead(Guest $guest): void
    {
        if (self::channelFor($guest) === 'cloud') {
            return;
        }
        $phones = array_filter(array_merge([$guest->phone, $guest->whatsapp_lid], $guest->altPhoneList()));
        $url = self::botUrl($guest->whatsapp_session, 'read');
        try {
            Http::timeout(5)->post($url, ['phones' => array_values($phones)]);
        } catch (\Throwable $e) {
            // Cosmetic: the ticks will be set next time
        }
    }

    /**
     * Edits a text message sent through the bot (WhatsApp allows it for 15 minutes after sending).
     * The official Cloud API doesn't allow editing messages.
     */
    public static function editText(string $jid, string $waId, string $text): array
    {
        $url = self::botUrl(self::botSessionForPhone($jid), 'edit');
        try {
            $res = Http::timeout(55)->post($url, ['jid' => $jid, 'id' => $waId, 'message' => $text]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'error' => 'No se pudo contactar al bot de WhatsApp.'];
        }
        return $res->successful() ? ['ok' => true] : ['ok' => false, 'error' => $res->json('error') ?: 'El bot no pudo editar el mensaje.'];
    }

    // Blue ticks on the guest's message (Cloud only)
    public static function markRead(string $messageId): void
    {
        if (self::cloudConfigured()) {
            self::cloudPost(['status' => 'read', 'message_id' => $messageId]);
        }
    }

    /**
     * Downloads incoming media (such as a WhatsApp voice note) from Meta's Cloud API by media ID.
     *
     * @return array{bytes: string, mime: string, ext: string}|null
     */
    public static function downloadCloudMedia(string $mediaId, int $maxBytes = 10485760): ?array
    {
        if (!self::cloudConfigured() || trim($mediaId) === '') {
            return null;
        }

        $cfg = config('whatsapp.cloud');
        try {
            $metaRes = Http::withToken($cfg['token'])
                ->timeout(15)
                ->get("https://graph.facebook.com/{$cfg['graph_version']}/{$mediaId}");

            if (!$metaRes->successful()) {
                Log::warning("[WhatsApp Cloud] No se pudo obtener metadata de media {$mediaId}: " . mb_substr($metaRes->body(), 0, 200));
                return null;
            }

            $url = (string) $metaRes->json('url', '');
            $fileSize = (int) $metaRes->json('file_size', 0);
            $mime = trim(explode(';', (string) $metaRes->json('mime_type', 'audio/ogg'))[0]) ?: 'audio/ogg';

            if ($url === '' || ($fileSize > 0 && $fileSize > $maxBytes)) {
                return null;
            }

            $binRes = Http::withToken($cfg['token'])->timeout(20)->get($url);
            if (!$binRes->successful()) {
                Log::warning("[WhatsApp Cloud] No se pudo descargar media {$mediaId} (HTTP {$binRes->status()})");
                return null;
            }

            $bytes = $binRes->body();
            if ($bytes === '' || strlen($bytes) > $maxBytes) {
                return null;
            }

            $ext = match ($mime) {
                'audio/mpeg', 'audio/mp3' => 'mp3',
                'audio/mp4', 'audio/m4a', 'audio/aac' => 'm4a',
                'audio/wav' => 'wav',
                'audio/webm' => 'webm',
                default => 'ogg',
            };

            return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext];
        } catch (\Throwable $e) {
            Log::warning("[WhatsApp Cloud] Error descargando media {$mediaId}: " . $e->getMessage());
            return null;
        }
    }

    // ───────── Baileys ─────────

    /**
     * URL of a bot's endpoint ("lead" = send, "read", "edit"). The session is the bot's BOT_SESSION; one not
     * listed in WHATSAPP_BOT_SESSIONS (or none) is the main bot (WHATSAPP_BOT_URL).
     */
    public static function botUrl(?string $session, string $endpoint = 'lead'): string
    {
        $sessions = config('whatsapp.bot_sessions', []);
        $base = $session && isset($sessions[$session])
            ? $sessions[$session]
            : rtrim(preg_replace('#/lead/?$#', '', (string) config('whatsapp.bot_url')), '/');
        return "{$base}/{$endpoint}";
    }

    /**
     * Bot the person with this phone (or WhatsApp LID / jid) talks to: the one their last message came in
     * through. null (main bot) when there is only one bot or they never wrote.
     */
    public static function botSessionForPhone(string $phone): ?string
    {
        $digits = self::digits(explode('@', $phone)[0]);
        if (empty(config('whatsapp.bot_sessions')) || strlen($digits) < 8) {
            return null;
        }
        return Cache::remember("wa:botsession:{$digits}", now()->addMinutes(10), function () use ($digits) {
            $last9 = substr($digits, -9);
            return Guest::whereNotNull('whatsapp_session')
                // Phones are saved as typed ("+595 982 333 444"): compare without spaces, dashes or "+"
                ->where(fn ($q) => $q->whereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') LIKE ?", ["%{$last9}%"])
                    ->orWhere('alt_phones', 'LIKE', "%{$last9}%")
                    ->orWhere('whatsapp_lid', $digits))
                ->orderByDesc('last_message_at')
                ->value('whatsapp_session') ?? '';
        }) ?: null;
    }

    // Name to show in the panel for the bot a guest talks to: only for the extra bots (null = the main one)
    public static function botLabel(?string $session): ?string
    {
        return $session && isset(config('whatsapp.bot_sessions', [])[$session]) ? $session : null;
    }

    // A guest wrote through a bot: from now on the panel answers them through that bot
    public static function rememberBotSession(Guest $guest, string $session, string $fromDigits): void
    {
        if ($session === '' || $guest->whatsapp_session === $session) {
            return;
        }
        // Quiet: it's not a change the planner made (no activity entry / live refresh for it)
        $guest->forceFill(['whatsapp_session' => $session])->saveQuietly();
        foreach (array_filter([self::digits((string) $guest->phone), self::digits($fromDigits), self::digits((string) $guest->whatsapp_lid)]) as $digits) {
            Cache::forget("wa:botsession:{$digits}");
        }
    }

    private static function baileys(array $payload, int $timeout): array
    {
        // The bot waits like a person ("escribiendo...", pauses, its queue of 15 s between first messages):
        // a short timeout would take a message that is on its way as failed
        $timeout = max($timeout, 55);
        try {
            $res = Http::timeout($timeout)->post(self::botUrl(self::botSessionForPhone((string) ($payload['phone'] ?? ''))), $payload);
        } catch (ConnectionException $e) {
            // cURL 7: the bot is down, nothing was sent. A timeout may have been sent anyway.
            $down = str_contains($e->getMessage(), 'cURL error 7');
            return ['ok' => false, 'retry' => $down, 'uncertain' => !$down, 'retry_after' => 300, 'error' => $e->getMessage()];
        }

        if ($res->successful()) {
            // WhatsApp's id of the sent message (to edit it later)
            $key = $res->json('responseExSave.key') ?? [];
            return ['ok' => true, 'channel' => 'baileys', 'wa_id' => $key['id'] ?? null, 'wa_jid' => $key['remoteJid'] ?? null];
        }
        // Bot up but its WhatsApp session is disconnected / busy
        return ['ok' => false, 'retry' => $res->serverError(), 'retry_after' => 600, 'error' => $res->body()];
    }

    // ───────── Cloud API ─────────

    private static function cloudText(string $phone, string $text): array
    {
        return self::cloudPost([
            'to' => $phone,
            'type' => 'text',
            'text' => ['body' => mb_substr($text, 0, 4096), 'preview_url' => true],
        ]);
    }

    private static function cloudImage(string $phone, string $media, string $caption): array
    {
        $image = self::mediaRef($media);
        if (!$image) {
            return self::cloudText($phone, $caption);
        }
        // Captions are limited to 1024 characters: longer texts go right after the image
        if (mb_strlen($caption) <= 1024) {
            return self::cloudPost(['to' => $phone, 'type' => 'image', 'image' => $image + ['caption' => $caption]]);
        }
        $sent = self::cloudPost(['to' => $phone, 'type' => 'image', 'image' => $image]);
        return $sent['ok'] ? self::cloudText($phone, $caption) : $sent;
    }

    /**
     * Sends the approved template for an action (invitation, reminder, pass, notice...): which template,
     * its language and whether its variables are named or numbered come from WhatsAppTemplates.
     */
    private static function template(string $phone, string $action, array $bodyParams, ?string $headerImage = null, array $quickReplies = [], ?string $urlSuffix = null): array
    {
        $tpl = WhatsAppTemplates::resolve($action);
        if (!$tpl) {
            return ['ok' => false, 'retry' => false, 'error' => 'Plantilla de WhatsApp no configurada (' . (WhatsAppTemplates::ACTIONS[$action]['label'] ?? $action) . ')'];
        }

        $components = [];
        if ($headerImage) {
            // The template has an image header: without the image Meta rejects it, so don't even try
            if (!($image = self::mediaRef($headerImage))) {
                return ['ok' => false, 'retry' => true, 'media_failed' => true, 'error' => 'No se pudo subir la imagen a WhatsApp'];
            }
            $components[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => $image]]];
        }
        // Params are passed by name (nombre, anfitriones...). A template created with numbered variables
        // ({{1}}, {{2}}...) gets them in the same order, without the names.
        $named = $tpl['named'];
        $components[] = [
            'type' => 'body',
            'parameters' => array_map(
                fn ($key, $p) => ['type' => 'text', 'text' => self::templateParam($p)]
                    + ($named && is_string($key) ? ['parameter_name' => $key] : []),
                array_keys($bodyParams),
                array_values($bodyParams),
            ),
        ];
        // "Visitar sitio web" button whose link ends in a variable: the end of the link (e.g. the guest's token)
        if ($urlSuffix !== null && $tpl['url_index'] !== null) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => (string) $tpl['url_index'],
                'parameters' => [['type' => 'text', 'text' => $urlSuffix]],
            ];
        }
        foreach (array_values($quickReplies) as $i => $payload) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (string) $i,
                'parameters' => [['type' => 'payload', 'payload' => $payload]],
            ];
        }

        $sent = self::cloudPost([
            'to' => self::digits($phone),
            'type' => 'template',
            'template' => [
                'name' => $tpl['name'],
                'language' => ['code' => $tpl['language']],
                'components' => $components,
            ],
        ]);
        // Template paused, deleted or changed in Meta: read the list again on the next send
        if (!$sent['ok'] && in_array((int) ($sent['code'] ?? 0), [132000, 132001, 132005, 132007, 132012, 132015, 132016], true)) {
            WhatsAppTemplates::forget();
        }
        return $sent;
    }

    private static function cloudPost(array $payload): array
    {
        $cfg = config('whatsapp.cloud');
        if (empty($cfg['phone_number_id']) || empty($cfg['token'])) {
            return ['ok' => false, 'retry' => false, 'error' => 'Faltan WHATSAPP_CLOUD_PHONE_NUMBER_ID / WHATSAPP_CLOUD_TOKEN en el .env'];
        }
        $url = "https://graph.facebook.com/{$cfg['graph_version']}/{$cfg['phone_number_id']}/messages";

        try {
            $res = Http::withToken($cfg['token'])->timeout(20)->post($url, ['messaging_product' => 'whatsapp'] + $payload);
        } catch (ConnectionException $e) {
            // Couldn't connect: nothing sent. A timeout after connecting may have been sent.
            $notConnected = str_contains($e->getMessage(), 'cURL error 6') || str_contains($e->getMessage(), 'cURL error 7');
            return ['ok' => false, 'retry' => $notConnected, 'uncertain' => !$notConnected, 'retry_after' => 300, 'error' => $e->getMessage()];
        }

        if ($res->successful()) {
            return ['ok' => true, 'id' => $res->json('messages.0.id')];
        }

        $code = (int) $res->json('error.code');
        $message = $res->json('error.error_data.details') ?: $res->json('error.message') ?: $res->body();
        // Rate limits / temporary problems on Meta's side: try again later
        $retry = $res->serverError() || in_array($code, [4, 80007, 130429, 131016, 131048, 131056], true);
        Log::warning("[WhatsApp Cloud] {$code}: {$message}");

        return ['ok' => false, 'retry' => $retry, 'retry_after' => 900, 'code' => $code, 'error' => "{$code}: {$message}"];
    }

    // Public URL as a link; a local file (event photo stored on the server) is uploaded to Meta first
    private static function mediaRef(string $media): ?array
    {
        if (preg_match('#^https?://#i', $media)) {
            return ['link' => $media];
        }
        if (!is_file($media)) {
            return null;
        }

        $cfg = config('whatsapp.cloud');
        try {
            $res = Http::withToken($cfg['token'])->timeout(60)
                ->attach('file', fopen($media, 'r'), basename($media))
                ->post("https://graph.facebook.com/{$cfg['graph_version']}/{$cfg['phone_number_id']}/media", [
                    'messaging_product' => 'whatsapp',
                    'type' => mime_content_type($media) ?: 'image/jpeg',
                ]);
            if ($res->successful() && $res->json('id')) {
                return ['id' => $res->json('id')];
            }
            Log::warning('[WhatsApp Cloud] No se pudo subir la imagen: ' . $res->body());
        } catch (\Throwable $e) {
            Log::warning('[WhatsApp Cloud] No se pudo subir la imagen: ' . $e->getMessage());
        }
        return null;
    }

    // Meta rejects template parameters with line breaks, tabs or 4+ spaces in a row
    private static function templateParam($value): string
    {
        $text = preg_replace('/\s*[\r\n\t]+\s*/u', ' · ', trim((string) $value));
        $text = preg_replace('/ {2,}/', ' ', $text);
        $text = mb_substr($text, 0, 1000);
        return $text !== '' ? $text : '-';
    }

    private static function firstName(Guest $guest): string
    {
        return trim(explode(' ', trim($guest->name))[0]) ?: $guest->name;
    }

    private static function digits(string $phone): string
    {
        return preg_replace('/[^\d]/', '', $phone);
    }
}
