<?php

namespace App\Services;

use App\Models\Guest;
use Carbon\Carbon;

/**
 * Builds the invitation / reminder text sent to a guest, shared by the queue job
 * and the single "send now" endpoint so both produce the same message.
 */
class WhatsAppMessage
{
    // Greeting variations so bulk sends aren't byte-identical (anti-spam)
    private const GREETINGS = [
        '¡Hola {nombre}! 👋',
        '¡Buenas {nombre}! 👋',
        '¡Hola {nombre}, qué tal! 👋',
        '¡Hola {nombre}! Espero que estés muy bien 👋',
        '¡Hola {nombre}! ¿Cómo estás? 😊',
        '¡Qué tal, {nombre}! 👋',
        '¡Hola, {nombre}! Te escribimos con mucha alegría ✨',
        '¡Hola {nombre}! Qué gusto saludarte 😊',
    ];

    // $mapsLink false: only the address, without the automatic Google Maps link (writing first through the bot)
    public static function build(Guest $guest, string $mode = 'invitation', bool $mapsLink = true): string
    {
        $event = $guest->event;
        if ($event->usesExternalInvitation()) {
            return ExternalInvitation::message($guest, $mode);
        }
        $greeting = self::GREETINGS[array_rand(self::GREETINGS)];

        $places = max(1, (int) $guest->passes);
        $placesText = $places > 1 ? "{$places} personas" : '1 persona';

        $isDigital = $event->hasDigitalInvitation();

        if ($mode === 'reminder') {
            $deadline = $event->rsvpDeadline();
            $template = GuestMessages::reminder($event, $greeting, $deadline ? $deadline->locale('es')->isoFormat('D [de] MMMM') : '');
        } else {
            if ($places === 1 && !empty($event->message_template_single)) {
                $template = $event->message_template_single;
            } else {
                $template = $event->message_template;
            }
            if (!$template) {
                $template = $isDigital
                    ? "{$greeting} Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\n💌 Ver tu invitación y confirmar: {link}"
                    : "{$greeting} Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\nRespondé directamente a este mensaje:\n1️⃣ 1 - Confirmar Asistencia\n2️⃣ 2 - No podré asistir";
            }
            if (!str_contains($template, '{nombre}')) {
                $template = "{$greeting}\n" . $template;
            }
            $template = self::filterConditionalTags($template, $places);
            if ($places === 1 && empty($event->message_template_single)) {
                $template = self::adaptSinglePluralPhrases($template, 1);
            }
            if ($isDigital) {
                $template = self::stripBotReplyPrompt($template);
            }
        }

        $rawLocation = $event->location ?? 'Por confirmar';
        if ($mapsLink && $rawLocation !== 'Por confirmar' && !str_starts_with($rawLocation, 'http')) {
            $formattedLocation = $rawLocation . "\n🗺️ Ver en Google Maps: https://maps.google.com/?q=" . urlencode($rawLocation);
        } else {
            $formattedLocation = $rawLocation;
        }

        // Group invitation: say how many places are reserved (custom templates can place it with {lugares})
        // Reminders always say it: it may come after correcting how many people the invitation is for
        if (($places > 1 || $mode === 'reminder') && !str_contains($template, '{lugares}')) {
            $line = "🎟️ Lugares reservados: *{lugares}*";
            $template = preg_match('/^.*(?:respond|💌)/imu', $template)
                ? preg_replace('/^(.*(?:respond|💌))/imu', $line . "\n\n$1", $template, 1)
                : $template . "\n\n" . $line;
        }

        // Digital invitation enabled: include each guest's personal web invitation + RSVP link automatically
        // unless the template already places {link} explicitly
        if ($isDigital && !str_contains($template, '{link}')) {
            $linkLine = "💌 Ver tu invitación y confirmar: {link}";
            $template = preg_match('/^.*respond/imu', $template)
                ? preg_replace('/^(.*respond)/imu', $linkLine . "\n\n$1", $template, 1)
                : $template . "\n\n" . $linkLine;
        }

        $built = str_replace(
            ['{nombre}', '{pareja}', '{lugar}', '{link}', '{lugares}'],
            [$guest->name, $event->couple_names ?? $event->title, $formattedLocation, url('/confirmar/' . $guest->token), $placesText],
            $template
        );

        // Make it unmistakable from the very first message that this is an automated confirmation bot
        // (only when the bot actually handles confirmations; digital invitations confirm on the web page)
        if (!$isDigital && !preg_match('/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/iu', $built)) {
            $hosts = GuestMessages::hosts($event);
            $built = rtrim($built) . "\n\n🤖 _Soy el asistente automático de confirmaciones de {$hosts} (chat automático)._";
        }

        return $built;
    }

    /**
     * Removes the default WhatsApp bot "Respondé ... 1 - Confirmar / 2 - No podré asistir" block
     * when the event uses a digital web invitation (where the bot does not interact with guests).
     */
    public static function stripBotReplyPrompt(string $text): string
    {
        $cleaned = preg_replace(
            '/\n*\s*respond[eé][^\n]*\n+\s*(?:1️⃣|\*?1\*?)[^\n]*\n+\s*(?:2️⃣|\*?2\*?)[^\n]*/iu',
            '',
            $text
        );
        return trim(preg_replace("/\n{3,}/", "\n\n", $cleaned ?? $text));
    }

    public static function filterConditionalTags(string $text, int $places): string
    {
        if ($places === 1) {
            $text = preg_replace('/\[(?:grupo|grupal|familia)\][\s\S]*?\[\/(?:grupo|grupal|familia)\]/iu', '', $text);
            $text = preg_replace('/\[individual\]([\s\S]*?)\[\/individual\]/iu', '$1', $text);
        } else {
            $text = preg_replace('/\[individual\][\s\S]*?\[\/individual\]/iu', '', $text);
            $text = preg_replace('/\[(?:grupo|grupal|familia)\]([\s\S]*?)\[\/(?:grupo|grupal|familia)\]/iu', '$1', $text);
        }
        return trim($text);
    }

    public static function adaptSinglePluralPhrases(string $text, int $places): string
    {
        if ($places === 1) {
            $text = preg_replace('/\s*e\s+indicarnos\s+cu[aá]ntas\s+(?:de\s+las\s+)?personas\s+(?:incluidas\s+en\s+su\s+invitaci[oó]n\s+)?asistir[aá]n\s*,?\s*/iu', ' ', $text);
            $text = preg_replace('/\s*recibirlos\s+de\s+la\s+mejor\s+manera/iu', ' recibirte de la mejor manera', $text);
            $text = preg_replace('/compartir\s+con\s+ustedes/iu', 'compartir contigo', $text);
        }
        return $text;
    }

    /**
     * Reminder text with its placeholders ({nombre}, {pareja}, {lugar}, {link}, {lugares}, {fecha_limite}): what the
     * planner starts from when editing the reminder before sending it.
     */
    public static function reminderTemplate(\App\Models\Event $event): string
    {
        if ($event->usesExternalInvitation()) {
            return ExternalInvitation::template($event, 'reminder');
        }
        $text = GuestMessages::reminder($event, '¡Hola {nombre}! 👋', '{fecha_limite}');
        if (!$event->rsvpDeadline()) {
            $text = preg_replace('/\n\n⏰[^\n]*\{fecha_limite\}[^\n]*/u', '', $text);
        }
        $line = "🎟️ Lugares reservados: *{lugares}*";
        return preg_match('/^.*(?:respond|💌 Ingres)/imu', $text)
            ? preg_replace('/^(.*(?:respond|💌 Ingres))/imu', $line . "\n\n$1", $text, 1)
            : $text . "\n\n" . $line;
    }

    /**
     * Values of the placeholders for a guest. $mapsLink false: only the address (writing first through the bot).
     */
    public static function placeholders(Guest $guest, bool $mapsLink = true): array
    {
        $event = $guest->event;
        $places = max(1, (int) $guest->passes);
        $rawLocation = $event->location ?? 'Por confirmar';
        $deadline = $event->rsvpDeadline();

        return [
            'nombre' => $guest->name,
            'pareja' => $event->couple_names ?? $event->title,
            'lugar' => $mapsLink && $rawLocation !== 'Por confirmar' && !str_starts_with($rawLocation, 'http')
                ? $rawLocation . "\n🗺️ Ver en Google Maps: https://maps.google.com/?q=" . urlencode($rawLocation)
                : $rawLocation,
            'link' => $event->usesExternalInvitation() ? $event->external_invitation_url : url('/confirmar/' . $guest->token),
            // External invitation: the data this guest still has to give
            'pedido' => $event->usesExternalInvitation() ? ExternalInvitation::requestFor($guest) : '',
            'lugares' => $places > 1 ? "{$places} personas" : '1 persona',
            'fecha_limite' => $deadline ? $deadline->locale('es')->isoFormat('D [de] MMMM') : 'la fecha indicada',
        ];
    }

    public const PLACEHOLDER_KEYS = ['nombre', 'pareja', 'lugar', 'link', 'lugares', 'fecha_limite', 'pedido'];

    /**
     * An edited text still has { } that are not one of the placeholders ("hasta el {28 de diciembre}"): the
     * guests would get the braces as they are. Returns what to tell the planner, or null when it's fine.
     */
    public static function bracesError(?string $text): ?string
    {
        $rest = str_replace(array_map(fn ($k) => '{' . $k . '}', self::PLACEHOLDER_KEYS), '', (string) $text);
        if (!preg_match('/\{[^{}]*\}|[{}]/u', $rest, $m)) {
            return null;
        }
        return "El texto tiene «{$m[0]}» y al invitado le llegaría con las llaves. Escribilo sin { } o usá los botones de datos (Nombre, Fecha límite...).";
    }

    // Line added to messages of events confirmed by the bot, so it's clear it is an automatic chat
    public static function botSignature(\App\Models\Event $event): string
    {
        return $event->hasDigitalInvitation()
            ? ''
            : "🤖 _Soy el asistente automático de confirmaciones de " . GuestMessages::hosts($event) . " (chat automático)._";
    }

    // A text written by the planner (with placeholders) for this guest, as it is sent
    public static function render(Guest $guest, string $template, bool $mapsLink = true): string
    {
        $values = self::placeholders($guest, $mapsLink);
        $built = str_replace(array_map(fn ($k) => '{' . $k . '}', array_keys($values)), array_values($values), trim($template));

        $signature = self::botSignature($guest->event);
        if ($signature !== '' && !preg_match('/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/iu', $built)) {
            $built .= "\n\n" . $signature;
        }
        return $built;
    }

    private static function deadlineText($event): string
    {
        $deadline = $event->rsvpDeadline();
        if (!$deadline) {
            return '';
        }
        return ' (' . $deadline->format('d/m/Y') . ')';
    }
}
