<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One message of an event's internal channel (hostesses at the door <-> planner). Only seen in the app.
 */
class EventTeamMessage extends Model
{
    public const UPDATED_AT = null;

    // Quick notices of the app
    public const TAGS = ['vip_arrived', 'table_issue', 'no_qr', 'need_help', 'smooth_flow'];

    protected $fillable = ['event_id', 'user_id', 'body', 'kind', 'tag'];

    protected $casts = ['created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'event_id' => (int) $this->event_id,
            'body' => $this->body,
            'kind' => $this->kind,
            'tag' => $this->tag,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'user' => $this->user?->only(['id', 'name', 'role']),
        ];
    }

    // Never goes back: two requests at once can't leave an older message as the last one seen
    public static function markRead(int $eventId, int $userId, int $messageId): void
    {
        DB::table('event_team_reads')->insertOrIgnore([
            'event_id' => $eventId, 'user_id' => $userId, 'last_read_message_id' => 0, 'updated_at' => now(),
        ]);
        DB::table('event_team_reads')
            ->where('event_id', $eventId)->where('user_id', $userId)
            ->where('last_read_message_id', '<', $messageId)
            ->update(['last_read_message_id' => $messageId, 'updated_at' => now()]);
    }

    /**
     * Messages of others the user hasn't seen, by event: [event_id => amount]. Events with none are left out.
     */
    public static function unreadByEvent(array $eventIds, int $userId): Collection
    {
        return static::query()
            ->from('event_team_messages as m')
            ->leftJoin('event_team_reads as r', fn ($join) => $join->on('r.event_id', '=', 'm.event_id')->where('r.user_id', '=', $userId))
            ->whereIn('m.event_id', $eventIds)
            ->whereRaw('m.id > COALESCE(r.last_read_message_id, 0)')
            ->where(fn ($q) => $q->whereNull('m.user_id')->orWhere('m.user_id', '!=', $userId))
            ->groupBy('m.event_id')
            ->selectRaw('m.event_id AS event_id, COUNT(*) AS total')
            ->toBase()
            ->pluck('total', 'event_id')
            ->map(fn ($total) => (int) $total);
    }
}
