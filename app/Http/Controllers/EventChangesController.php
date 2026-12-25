<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventTeamMessage;
use App\Models\Guest;
use App\Models\GuestMember;
use App\Models\GuestMessage;
use Illuminate\Support\Facades\Auth;

/**
 * "Did anything change in this event?" for the panel's live refresh: the screens ask every few seconds
 * and only reload the guest list / conversations when their version changes. A few aggregate queries on
 * indexed columns, never the data itself.
 */
class EventChangesController extends Controller
{
    public function show($eventId)
    {
        $event = Event::findOrFail($eventId);
        abort_unless(Auth::user()?->canAccessEvent($event), 403, 'Acceso denegado: no tenés permisos sobre este evento.');

        // Internal team channel (app)
        $team = [
            'team_messages' => (string) (int) EventTeamMessage::where('event_id', $event->id)->max('id'),
            'team_unread' => EventTeamMessage::unreadByEvent([$event->id], Auth::id())->get($event->id, 0),
        ];
        // Hostesses don't see the guests' WhatsApp conversations
        if (Auth::user()->isHostess()) {
            return response()->json(['messages' => null, 'unread' => 0] + $team);
        }

        // Guests and their named companions (confirmations, ID numbers, check-in, tables, edits, deletions)
        $guests = Guest::where('event_id', $event->id)
            ->selectRaw('COUNT(*) AS total, MAX(updated_at) AS changed, COALESCE(SUM(unread_messages), 0) AS unread')
            ->first();
        $members = GuestMember::where('event_id', $event->id)
            ->selectRaw('COUNT(*) AS total, MAX(updated_at) AS changed')
            ->first();

        // Conversations: new messages, edited ones and deleted ones
        $messages = GuestMessage::where('event_id', $event->id)
            ->selectRaw('COUNT(*) AS total, MAX(id) AS last_id, MAX(edited_at) AS edited')
            ->first();

        return response()->json([
            'guests' => md5(implode('|', [$guests->total, $guests->changed, $members->total, $members->changed])),
            'messages' => md5(implode('|', [$messages->total, $messages->last_id, $messages->edited])),
            'unread' => (int) $guests->unread,
        ] + $team);
    }
}
