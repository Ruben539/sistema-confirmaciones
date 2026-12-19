<?php

namespace App\Http\Controllers;

use App\Models\Event;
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
        ]);
    }
}
