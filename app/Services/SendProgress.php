<?php

namespace App\Services;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestActivity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Progress of the background sends of an event, one per kind (invitations, reminders, corrected location, corrected
 * places), so several can run at once. They go on with the panel closed: this only looks at what was sent and at
 * what is still in the queue. A finished one stays visible for a few minutes at 100 %.
 */
class SendProgress
{
    public const MODES = ['invitation', 'reminder', 'location', 'corrections'];

    // Modes of the job behind each kind of send
    private const JOBS = ['corrections' => ['reminder', 'correction', 'pass']];
    private const FAILED = [
        'invitation' => ['invitation_failed', 'Invitación:'],
        'reminder' => ['reminder_failed', 'Recordatorio:'],
        'location' => ['location_failed', 'Ubicación corregida:'],
        'corrections' => ['reminder_failed', 'Recordatorio:'],
    ];
    private const DAYS = 4; // the job retries for 3
    private const SHOW_FINISHED_MINUTES = 10;

    private static function key($eventId, string $mode): string
    {
        return "bulk:{$eventId}:{$mode}";
    }

    /**
     * Call it before queueing. A new send of the same kind while one is running joins it.
     * $location: the address of a location notice (a different one is a different send).
     */
    public static function start($eventId, string $mode, array $ids, ?string $location = null): void
    {
        $previous = Cache::get(self::key($eventId, $mode));
        $join = $previous && $previous['location'] === $location && !empty(self::of($eventId, $mode)['active']);
        // How many reminders each one had: only a new one counts as sent
        $reminders = Guest::whereIn('id', $ids)->pluck('reminder_count', 'id')->map(fn ($n) => (int) $n)->all();
        Cache::put(self::key($eventId, $mode), [
            'location' => $location,
            'reminders' => ($join ? $previous['reminders'] : []) + $reminders,
            'started' => $join ? $previous['started'] : now()->timestamp,
            'queued' => now()->timestamp,
        ], now()->addDays(self::DAYS));
        Cache::forget(self::key($eventId, $mode) . ':finished');
    }

    /**
     * A new send after stopping another one: what was stopped stays stopped (the mark isn't removed), only this
     * same second is let through so the new messages aren't taken as stopped too.
     */
    public static function allowNew($eventId): void
    {
        $key = SendWhatsAppMessageJob::cancelKey($eventId);
        if ((int) Cache::get($key, 0) >= now()->timestamp) {
            Cache::put($key, now()->timestamp - 1, now()->addDays(self::DAYS));
        }
    }

    // Messages queued before this moment skip themselves
    public static function cancel($eventId): void
    {
        Cache::put(SendWhatsAppMessageJob::cancelKey($eventId), now()->timestamp, now()->addDays(self::DAYS));
        foreach (self::MODES as $mode) {
            Cache::forget(self::key($eventId, $mode));
        }
    }

    // Every send running or just finished, and the first one's data at the top level
    public static function forEvent($eventId): array
    {
        if (!WhatsAppGateway::automationEnabled()) {
            return ['active' => false, 'automation' => false, 'sends' => []];
        }
        $sends = array_values(array_filter(array_map(fn ($mode) => self::of($eventId, $mode), self::MODES)));
        usort($sends, fn ($a, $b) => $b['active'] <=> $a['active']);
        return ($sends[0] ?? ['active' => false]) + ['sends' => $sends];
    }

    private static function of($eventId, string $mode): ?array
    {
        $bulk = Cache::get(self::key($eventId, $mode));
        if (!$bulk || empty($bulk['reminders'])) {
            return null;
        }
        // The location changed again: what was queued for the previous one is dropped (see SendWhatsAppMessageJob)
        $event = Event::find($eventId);
        if (!$event || ($mode === 'location' && $bulk['location'] !== LocationNotice::location($event))) {
            Cache::forget(self::key($eventId, $mode));
            return null;
        }

        $since = Carbon::createFromTimestamp($bulk['started'], config('app.timezone')); // local time, like the saved dates
        $ids = array_keys($bulk['reminders']);
        $guests = Guest::whereIn('id', $ids)->get()->each(fn ($g) => $g->setRelation('event', $event))->keyBy('id');
        $corrected = $mode !== 'corrections' ? [] : GuestActivity::whereIn('guest_id', $ids)
            ->where('action', 'count_corrected')->where('created_at', '>=', $since)->pluck('guest_id')->all();

        $sentIds = $guests->filter(fn (Guest $g) => match ($mode) {
            'invitation' => $g->whatsapp_status === 'sent',
            'location' => $g->location_notice_sent_at && Carbon::parse($g->location_notice_sent_at)->gte($since) && LocationNotice::alreadyTold($g),
            'reminder' => (int) $g->reminder_count > $bulk['reminders'][$g->id],
            default => in_array($g->id, $corrected) || (int) $g->reminder_count > $bulk['reminders'][$g->id],
        })->keys()->all();

        [$failedAction, $label] = self::FAILED[$mode];
        $failedIds = GuestActivity::whereIn('guest_id', $ids)->where('created_at', '>=', $since)
            ->where(fn ($q) => $q->where('action', $failedAction)
                ->orWhere(fn ($u) => $u->where('action', 'send_uncertain')->where('description', 'like', "{$label}%")))
            ->distinct()->pluck('guest_id')->all();
        $failedIds = array_diff($failedIds, $sentIds);

        // Still to go out: the ones in the queue. The rest answered meanwhile, were removed...
        $queue = self::queued($mode);
        $justQueued = $bulk['queued'] > now()->subMinutes(2)->timestamp;
        $waitingIds = $guests->except($sentIds)->filter(fn (Guest $g) => match (true) {
            $queue !== null && isset($queue[$g->id]) => true,
            in_array($g->id, $failedIds) => false,
            $queue !== null && !$justQueued => false,
            default => self::stillNeeded($g, $mode),
        })->keys()->all();
        $failedIds = array_diff($failedIds, $waitingIds);
        // Without the queue's table there is no way to know if they were lost: not shown forever
        if ($queue === null && $since->lt(now()->subDay())) {
            $waitingIds = [];
        }

        $total = count($ids);
        $left = count($waitingIds);
        $finishedKey = self::key($eventId, $mode) . ':finished';
        if ($left === 0) {
            Cache::add($finishedKey, now()->timestamp, now()->addDays(self::DAYS));
            if ((int) Cache::get($finishedKey) < now()->subMinutes(self::SHOW_FINISHED_MINUTES)->timestamp) {
                Cache::forget(self::key($eventId, $mode));
                return null;
            }
        } else {
            Cache::forget($finishedKey);
        }

        // When the next one may go out: its turn in the queue, or the pause after the previous one
        $next = $left && $queue ? min(array_intersect_key($queue, array_flip($waitingIds)) ?: [0]) : 0;
        if ($left) {
            $pauses = array_filter(array_map(fn ($line) => (int) Cache::get("wa:{$line}:next_at", 0), [WhatsAppThrottle::sessionForEvent($event), 'cloud']));
            $next = $next ?: ($pauses ? min($pauses) : 0);
        }
        $nextAt = $next > now()->timestamp ? Carbon::createFromTimestamp($next, config('app.timezone')) : null;
        $waiting = null;
        if ($left && (($nextAt && !$nextAt->isToday())
            || (in_array($mode, ['invitation', 'reminder'], true) && !WhatsAppGateway::cloudInvitationsAvailable() && WhatsAppGateway::baileysQuotaLeft() === 0))) {
            $waiting = 'Se alcanzó el límite de mensajes de hoy: sigue mañana, solo.';
        }

        return [
            'active' => $left > 0,
            'finished' => $left === 0,
            'mode' => $mode,
            // 100 % only when nothing is left
            'percent' => $total ? (int) floor(($total - $left) * 100 / $total) : 0,
            'total' => $total,
            'sent' => count($sentIds),
            'failed' => count($failedIds),
            'skipped' => max(0, $total - count($sentIds) - count($failedIds) - $left),
            'left' => $left,
            'next_at' => $nextAt?->toIso8601String(),
            'waiting' => $waiting,
            'worker_down' => $left > 0 && self::workerDown(),
            'started_at' => $since->toIso8601String(),
        ];
    }

    private static function stillNeeded(Guest $guest, string $mode): bool
    {
        return match ($mode) {
            'reminder' => $guest->event->usesExternalInvitation() ? ExternalInvitation::needsReminder($guest) : $guest->status === 'pending',
            'location' => LocationNotice::groupOf($guest) !== null,
            default => true,
        };
    }

    /**
     * Guests with a message of this kind in the queue: [guest id => when its turn comes]. null when the queue isn't
     * in the database.
     */
    private static function queued(string $mode): ?array
    {
        if (config('queue.default') !== 'database') {
            return null;
        }
        $modes = self::JOBS[$mode] ?? [$mode];
        $found = [];
        foreach (self::jobs()->where('payload', 'like', '%SendWhatsAppMessageJob%')->select('payload', 'available_at')->cursor() as $job) {
            $command = (string) (json_decode($job->payload, true)['data']['command'] ?? '');
            if (preg_match('/guestId";(?:i:|s:\d+:")(\d+)/', $command, $guest) && preg_match('/messageMode";s:\d+:"(\w+)"/', $command, $jobMode)
                && in_array($jobMode[1], $modes, true)) {
                $found[(int) $guest[1]] = min($found[(int) $guest[1]] ?? PHP_INT_MAX, (int) $job->available_at);
            }
        }
        return $found;
    }

    // Messages that should have gone out more than 2 minutes ago and nobody took: the queue worker
    // (php artisan queue:work) is not running on the server, so nothing is being sent
    private static function workerDown(): bool
    {
        return config('queue.default') === 'database'
            && self::jobs()->whereNull('reserved_at')->where('available_at', '<=', now()->subMinutes(2)->timestamp)->exists();
    }

    private static function jobs(): \Illuminate\Database\Query\Builder
    {
        return DB::connection(config('queue.connections.database.connection'))->table(config('queue.connections.database.table', 'jobs'));
    }
}
