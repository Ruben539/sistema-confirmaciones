<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Guest;

/**
 * Event whose digital invitation was made elsewhere (events.external_invitation_url): every detail is on that
 * link. The bot only collects the data chosen in the event's settings (rsvp_fields: ID number and / or dietary
 * restrictions) and reminds the link. The guest answers 1 / 2, and giving the data also confirms the invitation. What is asked depends on what each guest
 * still has to give, so changing the settings changes every message. Asking "1 / 2" can be turned off
 * (Event::botAsksAttendance): then only the data is asked.
 */
class ExternalInvitation
{
    // Same texts in the panel's previews: resources/js/externalInvitation.js
    private const FIRST = "¡Hola {nombre}! 💌 Todos los datos de la celebración de {pareja} están en tu invitación digital:\n{link}\n\n{pedido}";
    private const REMINDER = "¡Hola {nombre}! 👋 Te recordamos que todos los datos de la celebración de {pareja} están en tu invitación digital:\n{link}\n\n{pedido}";

    // Data the event asks for, in the order the bot asks it
    public static function asks(Event $event): array
    {
        return array_values(array_filter([
            $event->asksOnRsvp('bot_document') ? 'document' : null,
            $event->botAsksDietary() ? 'dietary' : null,
        ]));
    }

    // What this guest still has to give (it may have come in the Excel)
    public static function missing(Guest $guest): array
    {
        $saved = ['document' => $guest->document_number, 'dietary' => $guest->dietary_restrictions];
        return array_values(array_filter(self::asks($guest->event), fn ($key) => trim((string) $saved[$key]) === ''));
    }

    // Didn't answer yet, or confirmed with some data missing
    public static function needsReminder(Guest $guest): bool
    {
        return ($guest->status === 'pending' && $guest->event->botAsksAttendance())
            || (in_array($guest->status, ['pending', 'confirmed'], true) && self::missing($guest) !== []);
    }

    /**
     * What the guest has to answer ({pedido}): "1" / "2" and the data that is missing or, once confirmed, only the
     * data. Sending the data without the "1" confirms too. '' when there is nothing left to answer.
     */
    public static function request(array $missing, bool $confirmed = false): string
    {
        $document = in_array('document', $missing, true);
        $dietary = in_array('dietary', $missing, true);
        if (!$confirmed) {
            return "Respondé este mensaje con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder" . match (true) {
                $document => "\n\n📋 Si venís, mandanos también tu *número de cédula* (solo los números, ej: *1234567*) para la lista de ingreso." . ($dietary ? ' Después te preguntamos por la comida.' : ''),
                $dietary => "\n\n🍽️ Si venís, contanos también si tenés alguna *restricción alimentaria* (celíaco, vegetariano, sin lactosa…).",
                default => '',
            };
        }
        return match (true) {
            $document => '📋 Para la lista de ingreso, respondé este mensaje con tu *número de cédula* (solo los números, ej: *1234567*).' . ($dietary ? ' Después te preguntamos por la comida.' : ''),
            $dietary => '🍽️ Para organizar la comida, contanos si tenés alguna *restricción alimentaria* (celíaco, vegetariano, sin lactosa…) o respondé *Ninguna*.',
            default => '',
        };
    }

    public static function requestFor(Guest $guest): string
    {
        return in_array($guest->status, ['pending', 'confirmed'], true) ? self::request(self::missing($guest), $guest->status === 'confirmed' || !$guest->event->botAsksAttendance()) : '';
    }

    public static function template(Event $event, string $mode = 'invitation'): string
    {
        if ($mode === 'reminder') {
            return self::REMINDER;
        }
        return trim((string) $event->external_invitation_text) ?: self::FIRST;
    }

    // First message or reminder as this guest gets it. $custom: reminder text edited before sending
    public static function message(Guest $guest, string $mode, ?string $custom = null): string
    {
        $event = $guest->event;
        $text = str_replace('{pedido}', self::requestFor($guest), $custom ?: self::template($event, $mode));
        // The first message always carries the link, even if the text was edited without it
        if ($mode !== 'reminder' && !str_contains($text, '{link}') && !str_contains($text, (string) $event->external_invitation_url)) {
            $text .= "\n\n💌 {link}";
        }
        return WhatsAppMessage::render($guest, trim(preg_replace("/\n{3,}/", "\n\n", $text)));
    }

    /**
     * Official number: the invitation template that is already approved, with its "Sí" / "No" buttons, when the event
     * asks for the attendance and this guest hasn't answered. A reminder edited before sending goes as written.
     */
    public static function usesButtons(Guest $guest, string $mode, ?string $custom = null): bool
    {
        return $guest->event->botAsksAttendance() && $guest->status === 'pending' && !($mode === 'reminder' && $custom);
    }

    // Values of that template: the link goes with the place, and the reminder says it is one
    public static function buttonParams(Guest $guest, string $mode): array
    {
        $event = $guest->event;
        $hosts = GuestMessages::hosts($event);
        $places = max(1, (int) $guest->passes);
        $date = $event->event_date ? \Carbon\Carbon::parse($event->event_date)->locale('es')->isoFormat('dddd D [de] MMMM') : null;
        $location = trim((string) $event->location);
        return [
            'nombre' => self::name($guest),
            'invitacion' => ($mode === 'reminder' ? 'Te recordamos que ' : '') . $hosts . (GuestMessages::isPlural($hosts) ? ' te invitan' : ' te invita')
                . ' a su celebración' . ($date ? " el {$date}" : '') . ' ✨',
            'lugar' => ($location !== '' ? "{$location} · Todos" : 'Todos') . " los datos están en tu invitación digital: {$event->external_invitation_url}",
            'lugares' => $places === 1 ? '1 persona' : "{$places} personas",
        ];
    }

    // What arrives with the buttons (previews and the chat's log); null if Meta's template can't be read
    public static function buttonText(Guest $guest, string $mode): ?string
    {
        $template = WhatsAppTemplates::render('invitation', self::buttonParams($guest, $mode));
        return $template ? $template['text'] . "\n\n" . implode("\n", array_map(fn ($b) => "[ {$b} ]", $template['buttons'])) : null;
    }

    // What to keep in the chat after sending: the template with the buttons if that is what went out, otherwise $text
    public static function arrived(Guest $guest, string $mode, string $channel, string $text, ?string $custom = null): string
    {
        return $channel === 'cloud' && $guest->event?->usesExternalInvitation() && self::usesButtons($guest, $mode, $custom)
            ? self::buttonText($guest, $mode) ?? $text : $text;
    }

    // ───────── Answers of the bot ─────────

    private static function name(Guest $guest): string
    {
        return WhatsAppGateway::guestFirstName($guest);
    }

    private static function withRequest(Guest $guest, string $text): string
    {
        return trim($text . "\n\n" . self::requestFor($guest));
    }

    // Data saved: thanks, confirmed (the reply carries the pass), and the next thing to ask or the link
    public static function saved(Guest $guest, ?string $document, ?string $diet, bool $asked, bool $confirmedNow): string
    {
        $done = array_filter([
            $document ? "Anotamos tu cédula *{$document}* ✅" : null,
            $diet === null ? null : ($diet === 'Sin restricciones' ? 'Anotamos que no tenés restricciones alimentarias 🍽️' : "Anotamos para la cocina: *{$diet}* 🍽️"),
        ]);
        $text = '¡Gracias, ' . self::name($guest) . '! ' . implode("\n", $done);
        if ($confirmedNow) {
            $text .= "\n\n" . self::confirmedText($guest);
        }
        if (self::missing($guest) === [] || $asked) {
            $text .= "\n\n💌 Recordá que todos los datos de la celebración están en tu invitación digital:\n{$guest->event->external_invitation_url}";
        }
        return self::withRequest($guest, $text);
    }

    public static function details(Guest $guest): string
    {
        return self::withRequest($guest, '¡Hola, ' . self::name($guest) . '! 😊 El lugar, el horario y todos los datos de la celebración están en tu invitación digital:'
            . "\n{$guest->event->external_invitation_url}\n\nSi no lo encontrás ahí, la organización te responde.");
    }

    public static function forwarded(Guest $guest): string
    {
        return '¡Gracias, ' . self::name($guest) . '! Le pasamos tu consulta a la organización para que te responda 🙌';
    }

    private static function confirmedText(Guest $guest): string
    {
        $people = $guest->groupSize();
        return '🎉 Tu asistencia quedó *confirmada*' . ($people > 1 ? " para *{$people} personas*" : '') . '.'
            . ' En la imagen te dejamos tu pase de ingreso 🎟️: mostralo en la recepción.';
    }

    // "Sí, voy": confirmed, and what is still missing
    public static function confirmed(Guest $guest): string
    {
        return self::withRequest($guest, '¡Gracias, ' . self::name($guest) . '! ' . self::confirmedText($guest)
            . "\n\n💌 Todos los datos de la celebración están en tu invitación digital:\n{$guest->event->external_invitation_url}");
    }

    public static function pass(Guest $guest): string
    {
        return self::withRequest($guest, '¡Acá va, ' . self::name($guest) . '! En la imagen está tu pase de ingreso 🎟️: mostralo en la recepción.');
    }

    public static function recounted(Guest $guest): string
    {
        $people = $guest->groupSize();
        return self::withRequest($guest, '¡Listo, ' . self::name($guest) . '! Anotamos *' . ($people === 1 ? '1 persona' : "{$people} personas") . '* ✅ Tu pase es el mismo.');
    }

    // Something about coming that isn't a clear yes or no, or already confirmed
    public static function attendance(Guest $guest): string
    {
        $text = $guest->status === 'confirmed'
            ? '¡Sí, ' . self::name($guest) . '! Tu asistencia ya está confirmada ✅'
            : '¡Gracias, ' . self::name($guest) . '! 💛';
        return self::withRequest($guest, $text . "\n\n💌 Los datos de la celebración están en tu invitación digital:\n{$guest->event->external_invitation_url}");
    }

    public static function notComing(Guest $guest): string
    {
        return 'Gracias por avisarnos, ' . self::name($guest) . ' 💛 Anotamos que no vas a poder venir.'
            . "\n\nSi cambiás de idea, respondé *1*.";
    }

    /**
     * Free answer written by the AI: with the link if they asked something and, at most once an hour, what is still to
     * be answered. null = it has a link that isn't the event's (made up), so it isn't used.
     */
    public static function fromAi(Guest $guest, string $reply, bool $question): ?string
    {
        $event = $guest->event;
        $known = $event->external_invitation_url . ' ' . $event->location . ' ' . ($event->gift_settings['external_registry_url'] ?? '') . ' ' . ($event->gift_settings['notes'] ?? '');
        preg_match_all('#(?:https?://|www\.)[^\s*<>()]+#iu', $reply, $links);
        foreach ($links[0] as $link) {
            if (!str_contains($known, rtrim($link, '.,;:!?'))) {
                return null;
            }
        }
        if ($question && !str_contains($reply, (string) $event->external_invitation_url)) {
            $reply .= "\n\n💌 Tu invitación digital:\n{$event->external_invitation_url}";
        }
        return \Illuminate\Support\Facades\Cache::add("external_request:{$guest->id}", true, now()->addHour()) ? self::withRequest($guest, $reply) : $reply;
    }

    public static function notUnderstood(Guest $guest): string
    {
        return self::withRequest($guest, '¡Hola, ' . self::name($guest) . '! 😊 Tu mensaje ya le llegó a la organización. Todos los datos de la celebración están en tu invitación digital:'
            . "\n{$guest->event->external_invitation_url}");
    }
}
