<?php

namespace App\Services;

use App\Models\Guest;

/**
 * When each message of a bulk send is queued for: every number has its own line, so the long pauses that
 * protect the bot's number don't hold back what goes out through the official one (1 to 3 seconds apart).
 * It is only the plan: the real pace and daily limits are still enforced when sending (WhatsAppThrottle).
 */
class SendSchedule
{
    private array $next = [];
    private int $botLeft;
    private int $last = 0;

    public function __construct()
    {
        $this->botLeft = WhatsAppGateway::baileysQuotaLeft();
    }

    /**
     * Which number writes: the guest's own, or by the event (auto = the bot up to its daily quota). QR passes and
     * corrections go to someone who already talks to us: their number, outside the first-message quota. The
     * corrected location picks the number like an invitation (so it doesn't wait for a bot that is down), but to
     * someone who confirmed it isn't a first message either.
     * @return array{0: string, 1: bool} channel, and whether it is a first message (uses the bot's daily quota)
     */
    public static function route(Guest $guest, string $mode): array
    {
        if (in_array($mode, ['pass', 'correction'], true)) {
            return [WhatsAppGateway::channelFor($guest), false];
        }
        return [WhatsAppGateway::channelForInvitation($guest), !($mode === 'location' && LocationNotice::knowsUs($guest))];
    }

    // Seconds from now for this guest's message
    public function delayFor(Guest $guest, string $mode): int
    {
        [$channel, $first] = self::route($guest, $mode);
        if ($channel === 'baileys' && $first) {
            // The quota is used up as the messages go out: from there on, the official number writes
            if ($this->botLeft > 0) {
                $this->botLeft--;
            } elseif (($guest->event?->whatsapp_channel ?: 'auto') !== 'baileys' && WhatsAppGateway::cloudInvitationsAvailable()) {
                $channel = 'cloud';
            }
        }

        $line = $channel === 'cloud' ? 'cloud' : WhatsAppThrottle::sessionForEvent($guest->event);
        $delay = $this->next[$line] ?? 0;
        $this->next[$line] = $delay + ($channel === 'cloud'
            ? WhatsAppThrottle::randomGap('whatsapp.cloud_min_delay', 'whatsapp.cloud_max_delay')
            : WhatsAppThrottle::randomGap());
        $this->last = max($this->last, $delay);
        return $delay;
    }

    // Until the last one goes out
    public function minutes(): int
    {
        return max(1, (int) ceil($this->last / 60));
    }
}
