<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventTeamMessage;
use App\Models\Guest;
use App\Models\GuestMember;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Mobile app: internal channel of each event (hostesses at the door <-> planner) and the radar with all the
 * user's events at once.
 */
class TeamChannelController extends Controller
{
    // Also in finished events: a party goes on after midnight, when its date is already "past"
    private function findEvent($eventId): Event
    {
        $event = Event::findOrFail($eventId);
        abort_unless(Auth::user()?->canAccessEvent($event), 403, 'Acceso denegado: no tenés permisos sobre este evento.');
        return $event;
    }

    // Latest 300 messages, oldest first. Opening the channel marks it as read.
    public function index($eventId)
    {
        $event = $this->findEvent($eventId);

        $messages = EventTeamMessage::with('user:id,name,role')
            ->where('event_id', $event->id)
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->reverse()
            ->values();

        if ($messages->isNotEmpty()) {
            EventTeamMessage::markRead($event->id, Auth::id(), $messages->last()->id);
        }

        return response()->json(['messages' => $messages->map->toApi()]);
    }

    public function store(Request $request, $eventId)
    {
        $event = $this->findEvent($eventId);
        $validated = $request->validate([
            'body' => 'required|string|max:1000',
            // "system" is only for the server
            'kind' => ['nullable', Rule::in(['text', 'alert'])],
            'tag' => ['nullable', Rule::in(EventTeamMessage::TAGS)],
        ]);

        $message = EventTeamMessage::create([
            'event_id' => $event->id,
            'user_id' => Auth::id(),
            'body' => $validated['body'],
            'kind' => $validated['kind'] ?? 'text',
            'tag' => $validated['tag'] ?? null,
        ]);
        EventTeamMessage::markRead($event->id, Auth::id(), $message->id);

        return response()->json(['message' => $message->load('user:id,name,role')->toApi()], 201);
    }

    /**
     * Door progress and unread team messages of every event of the user. Asked every 20 s: only totals
     * from the database, with the same rules as the guest list's stats (GuestController::index).
     */
    public function liveSummary()
    {
        $user = Auth::user();
        abort_unless($user->isAdmin() || $user->isPlanner(), 403, 'Acceso denegado.');

        $events = Event::query()
            ->when(!$user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->get(['id', 'title', 'couple_names', 'event_date', 'location', 'status', 'is_enabled']);
        $ids = $events->pluck('id')->all();

        $in = "(status = 'attended' OR attended_at IS NOT NULL)";
        $confirmed = "(status IN ('confirmed', 'attended') OR attended_at IS NOT NULL)";
        $detail = '(COALESCE(confirmed_adults, 0) + COALESCE(confirmed_youth, 0) + COALESCE(confirmed_children, 0))';
        $invited = '(COALESCE(adults, 0) + COALESCE(youth, 0) + COALESCE(children, 0))';
        $guests = Guest::whereIn('event_id', $ids)
            ->groupBy('event_id')
            ->selectRaw("event_id,
                SUM(CASE WHEN {$confirmed} THEN 1 ELSE 0 END) AS confirmed_count,
                SUM(CASE WHEN {$in} THEN 1 ELSE 0 END) AS attended_count,
                SUM(CASE WHEN NOT {$confirmed} THEN 0 WHEN {$detail} > 0 THEN {$detail} WHEN {$invited} > 0 THEN {$invited} ELSE 1 END) AS confirmed_people,
                SUM(CASE WHEN NOT {$in} THEN 0 WHEN attended_people > 0 THEN attended_people WHEN confirmed_passes > 0 THEN confirmed_passes WHEN passes > 0 THEN passes ELSE 1 END) AS attended_total,
                MAX(attended_at) AS last_in")
            ->toBase()->get()->keyBy('event_id');
        // Companions who arrived later than the rest of their group
        $membersIn = GuestMember::whereIn('event_id', $ids)->groupBy('event_id')
            ->selectRaw('event_id, MAX(attended_at) AS last_in')
            ->toBase()->pluck('last_in', 'event_id');

        $unread = EventTeamMessage::unreadByEvent($ids, $user->id);
        $lastMessages = EventTeamMessage::with('user:id,name')
            ->whereIn('id', EventTeamMessage::whereIn('event_id', $ids)->groupBy('event_id')->selectRaw('MAX(id)'))
            ->get()->keyBy('event_id');

        return response()->json([
            'events' => $events->map(function (Event $event) use ($guests, $membersIn, $unread, $lastMessages) {
                $door = $guests->get($event->id);
                $lastIn = max($door->last_in ?? null, $membersIn->get($event->id));
                $last = $lastMessages->get($event->id);
                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'couple_names' => $event->couple_names,
                    'event_date' => $event->event_date,
                    'location' => $event->location,
                    'is_active' => $event->isActive(),
                    'confirmed_count' => (int) ($door->confirmed_count ?? 0),
                    'attended_count' => (int) ($door->attended_count ?? 0),
                    'confirmed_passes' => (int) ($door->confirmed_people ?? 0),
                    'attended_passes' => (int) ($door->attended_total ?? 0),
                    'last_checkin_at' => $lastIn ? Carbon::parse($lastIn)->toIso8601ZuluString() : null,
                    'team_unread' => $unread->get($event->id, 0),
                    'last_team_message' => $last ? [
                        'body' => $last->body,
                        'kind' => $last->kind,
                        'user_name' => $last->user?->name,
                        'created_at' => $last->created_at?->toIso8601ZuluString(),
                    ] : null,
                ];
            })->values(),
        ]);
    }
}
