<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Guest;
use Illuminate\Database\Eloquent\Builder;

/**
 * "The location we sent you was wrong, this is the right one": who gets it and what it says. Confirmed guests
 * and those who didn't answer yet get different texts, and each group is sent on its own.
 */
class LocationNotice
{
    public const GROUPS = ['confirmed', 'pending'];

    // Confirmed (not at the party yet), or invited by WhatsApp and still without an answer
    public static function guests(Event $event): Builder
    {
        return Guest::with('event')->where('event_id', $event->id)
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->where(fn ($q) => $q->where('status', 'confirmed')
                ->orWhere(fn ($p) => $p->where('status', 'pending')->where('whatsapp_status', 'sent')));
    }

    // null = this guest doesn't get it (declined, already in, never invited)
    public static function groupOf(Guest $guest): ?string
    {
        return match (true) {
            $guest->status === 'confirmed' => 'confirmed',
            $guest->status === 'pending' && $guest->whatsapp_status === 'sent' => 'pending',
            default => null,
        };
    }

    public static function location(?Event $event): string
    {
        return trim((string) $event?->location);
    }

    public static function alreadyTold(Guest $guest): bool
    {
        return $guest->location_notice !== null && $guest->location_notice === self::location($guest->event);
    }

    // The bot takes the answer of a pending guest in the chat (not on a web page, nor by other means)
    public static function botConfirms(Event $event): bool
    {
        return !$event->hasDigitalInvitation() && !$event->botOnlyTakesDocument() && !self::onlyData($event);
    }

    // External invitation where the attendance isn't asked
    private static function onlyData(Event $event): bool
    {
        return $event->usesExternalInvitation() && !$event->botAsksAttendance();
    }

    // Starting text of a group, with its placeholders (the planner can edit it before sending)
    public static function template(Event $event, string $group): string
    {
        $text = "¡Hola {nombre}! 🙏 Te pedimos disculpas: la ubicación que te enviamos para la celebración de {pareja} tenía un error."
            . "\n\nLa correcta es:\n📍 {lugar}";

        if ($group === 'confirmed') {
            return $text . "\n\nTu confirmación sigue igual, no tenés que hacer nada. ¡Gracias por tu comprensión! 💛";
        }
        $deadline = $event->rsvpDeadline();
        if (($deadline && now()->greaterThan($deadline)) || $event->botOnlyTakesDocument() || self::onlyData($event)) {
            return $text . "\n\n¡Gracias por tu comprensión! 💛";
        }
        $text .= "\n\nTodavía estás a tiempo de confirmar tu asistencia.";
        return $event->hasDigitalInvitation()
            ? $text . " Podés hacerlo desde tu invitación web:\n{link}"
            : $text . " Respondé este mensaje con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder";
    }

    /**
     * Someone who confirmed and already has a chat with one of our numbers: it isn't writing first, so the
     * bot's quota for first messages doesn't apply and the Maps link can go through the bot too.
     */
    public static function knowsUs(Guest $guest): bool
    {
        return $guest->status === 'confirmed' && !empty($guest->whatsapp_channel);
    }

    public static function mapsLink(Guest $guest, string $channel): bool
    {
        return $channel === 'cloud' || self::knowsUs($guest);
    }

    // Goes inside Meta's approved "notice" template, which already says hello by itself
    public static function insideTemplate(Guest $guest, string $channel): bool
    {
        return $channel === 'cloud' && !WhatsAppGateway::inWindow((string) $guest->phone);
    }

    public static function render(Guest $guest, string $template, string $channel): string
    {
        if (self::insideTemplate($guest, $channel)) {
            $template = self::withoutGreeting($template);
        }
        return WhatsAppMessage::render($guest, $template, self::mapsLink($guest, $channel));
    }

    // Same rule in the panel's preview (LocationNoticeModal.jsx)
    public static function withoutGreeting(string $template): string
    {
        return preg_replace('/^\s*¡?\s*hola[^!\n]*!\s*(?:👋\s*)?/iu', '', $template) ?? $template;
    }
}
