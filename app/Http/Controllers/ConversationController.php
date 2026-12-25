<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * "Mensajes": every WhatsApp conversation goes through the event's single number (the bot), so the
 * planner reads and answers her guests from the panel, per event. The admin can delete messages to
 * keep the database small (the movements history is a separate table and is not affected).
 */
class ConversationController extends Controller
{
    private function authorizeEvent(Event $event, bool $requireActive = false): void
    {
        abort_unless(Auth::user()?->canAccessEvent($event), 403, 'Acceso denegado: no tenés permisos sobre este evento.');
        if ($requireActive && !$event->isActive()) {
            abort(403, "Acceso denegado: {$event->inactiveReason()} No se pueden enviar ni editar mensajes de WhatsApp en un evento finalizado o inactivo.");
        }
    }

    private function requireAdmin(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403, 'Solo el administrador puede eliminar mensajes.');
    }

    /**
     * Conversations of one event, newest first, with the last message and what needs attention.
     */
    public function index($eventId)
    {
        $event = Event::findOrFail($eventId);
        $this->authorizeEvent($event);

        $guests = Guest::where('event_id', $event->id)
            ->whereNotNull('last_message_at')
            // Like WhatsApp: the chat with the latest message first, sent or received (the ones waiting for a
            // person keep their mark and their filter)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get(['id', 'name', 'phone', 'status', 'table_number', 'last_message_at', 'unread_messages', 'needs_reply', 'whatsapp_channel', 'whatsapp_session']);

        // Last message of each conversation in one query
        $lastIds = GuestMessage::whereIn('guest_id', $guests->pluck('id'))
            ->select(DB::raw('MAX(id) as id'))
            ->groupBy('guest_id')
            ->pluck('id');
        $lastMessages = GuestMessage::whereIn('id', $lastIds)->get()->keyBy('guest_id');

        return response()->json([
            'conversations' => $guests->map(fn ($g) => [
                'guest_id' => $g->id,
                'name' => $g->name,
                'phone' => $g->phone,
                'status' => $g->status,
                'table_number' => $g->table_number,
                'last_message_at' => $g->last_message_at,
                'unread' => $g->unread_messages,
                'needs_reply' => $g->needs_reply,
                'channel' => $g->whatsapp_channel,
                // Bot (number) they talk to when there is more than one; null = the main one
                'bot_session' => \App\Services\WhatsAppGateway::botLabel($g->whatsapp_session),
                'last_message' => optional($lastMessages->get($g->id), fn ($m) => [
                    'author' => $m->author,
                    'body' => mb_substr($m->body, 0, 140),
                ]),
            ])->values(),
            'totals' => [
                'unread' => (int) $guests->sum('unread_messages'),
                'needs_reply' => $guests->where('needs_reply', true)->count(),
                'messages' => GuestMessage::where('event_id', $event->id)->count(),
            ],
        ]);
    }

    /**
     * Unread chats the bot left to a person, in all the user's events: the app asks in the background and
     * shows a notification for the ones that are new (by message_id, the guest's last message).
     */
    public function waiting()
    {
        $user = Auth::user();
        $guests = Guest::with('event')
            ->where('needs_reply', true)
            ->where('unread_messages', '>', 0)
            // Older ones were already seen in the panel or are no longer news
            ->where('last_message_at', '>=', now()->subDays(2))
            ->when(!$user->isAdmin(), fn ($q) => $q->whereHas('event', fn ($q) => $q->where('user_id', $user->id)))
            ->orderByDesc('last_message_at')
            ->limit(50)
            ->get()
            ->filter(fn (Guest $g) => $g->event && $user->canAccessEvent($g->event));

        $lastIds = GuestMessage::whereIn('guest_id', $guests->pluck('id'))->where('direction', 'in')
            ->select(DB::raw('MAX(id) as id'))->groupBy('guest_id')->pluck('id');
        $last = GuestMessage::whereIn('id', $lastIds)->get()->keyBy('guest_id');

        return response()->json([
            'waiting' => $guests->filter(fn ($g) => $last->has($g->id))->map(fn ($g) => [
                'guest_id' => $g->id,
                'name' => $g->name,
                'event_id' => $g->event_id,
                'event' => $g->event->couple_names ?: $g->event->title,
                'unread' => (int) $g->unread_messages,
                'message_id' => $last[$g->id]->id,
                'text' => mb_strimwidth($last[$g->id]->body, 0, 180, '…'),
            ])->values(),
        ]);
    }

    /**
     * Full conversation of a guest (latest 300 messages). Opening it marks it as read.
     */
    public function show($guestId)
    {
        $guest = Guest::with('event')->findOrFail($guestId);
        $this->authorizeEvent($guest->event);

        $messages = GuestMessage::with('user:id,name')
            ->where('guest_id', $guest->id)
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->reverse()
            ->values();

        if ($guest->unread_messages > 0) {
            $guest->update(['unread_messages' => 0]);
            // Read in the panel = read in WhatsApp (blue ticks for the guest)
            \App\Services\WhatsAppGateway::markChatRead($guest);
        }

        return response()->json([
            'guest' => $guest->only(['id', 'name', 'phone', 'alt_phones', 'status', 'table_number', 'needs_reply', 'notes', 'whatsapp_channel', 'passes', 'confirmed_passes', 'whatsapp_status'])
                + ['bot_session' => \App\Services\WhatsAppGateway::botLabel($guest->whatsapp_session)],
            'messages' => $messages,
        ]);
    }

    /**
     * Another guest of the event named at the start of the message ("¡Buenas Belen Ezquer!" in Benjamin's
     * chat): probably pasted in the wrong chat. Only full names, so "Hola Ana" never gets in the way.
     */
    private function otherGuestNamed(Guest $guest, string $message): ?string
    {
        $clean = fn (string $t) => ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(\Illuminate\Support\Str::ascii($t)))) . ' ';
        $start = $clean(mb_substr($message, 0, 120));
        $own = $clean($guest->name);
        if (str_contains($start, $own)) {
            return null;
        }

        return Guest::where('event_id', $guest->event_id)->where('id', '!=', $guest->id)->pluck('name')
            ->first(function ($name) use ($clean, $start, $own) {
                $other = $clean((string) $name);
                return str_word_count(trim($other)) >= 2 && $other !== $own && str_contains($start, $other);
            });
    }

    /**
     * The planner answers from the panel: the message goes out from the event's WhatsApp number.
     */
    public function reply(Request $request, $guestId)
    {
        $guest = Guest::with('event')->findOrFail($guestId);
        $this->authorizeEvent($guest->event, true);

        $validated = $request->validate(['message' => 'required|string|max:2000']);
        $phone = preg_replace('/[^\d]/', '', (string) $guest->phone);
        if (!$phone) {
            return response()->json(['message' => 'Este invitado no tiene un teléfono registrado.'], 422);
        }

        if (!$request->boolean('confirm_name') && ($other = $this->otherGuestNamed($guest, $validated['message']))) {
            return response()->json([
                'needs_confirmation' => true,
                'message' => "El mensaje nombra a {$other}, pero este chat es de {$guest->name}. ¿Enviarlo igual?",
            ], 409);
        }

        // Writing first to someone the number never talked to is what gets the bot's number banned: it uses
        // the same daily quota as invitations
        $channel = \App\Services\WhatsAppGateway::channelFor($guest);
        $firstContact = $guest->whatsapp_status !== 'sent' && !GuestMessage::where('guest_id', $guest->id)->exists();
        if ($firstContact && $channel === 'baileys' && \App\Services\WhatsAppGateway::baileysQuotaLeft() === 0) {
            return response()->json([
                'message' => 'Hoy ya se usó el cupo de primeros mensajes del bot (para proteger el número). A este invitado nunca se le escribió: probá mañana o enviale primero la invitación.',
            ], 429);
        }

        // Official API: more than 24 h after the guest's last message it goes as the approved "notice" template
        $result = \App\Services\WhatsAppGateway::sendText($phone, $validated['message'], null, [
            'channel' => $channel,
            'manual' => true,
            'name' => trim(explode(' ', trim($guest->name))[0]),
            'timeout' => 30,
        ]);
        if (!$result['ok']) {
            return response()->json([
                'message' => !empty($result['retry'])
                    ? 'No se pudo contactar al WhatsApp del sistema. Intentá de nuevo en unos minutos.'
                    : 'El WhatsApp del sistema no pudo enviar el mensaje' . (!empty($result['error']) ? ' (' . $result['error'] . ')' : '') . '.',
            ], 502);
        }

        if ($firstContact && $channel === 'baileys') {
            \App\Services\WhatsAppGateway::countBaileysColdSend();
        }

        $message = GuestMessage::create([
            'event_id' => $guest->event_id,
            'guest_id' => $guest->id,
            'direction' => 'out',
            'author' => 'planner',
            'user_id' => Auth::id(),
            'body' => $validated['message'],
            'channel' => $result['channel'] ?? $channel,
            'wa_id' => $result['wa_id'] ?? null,
            'wa_jid' => $result['wa_jid'] ?? null,
        ]);
        $guest->update(['needs_reply' => false, 'unread_messages' => 0, 'last_message_at' => now()]);

        return response()->json([
            'message' => 'Mensaje enviado.',
            'sent' => $message->load('user:id,name'),
        ], 201);
    }

    /**
     * Edits a message written from the panel, like WhatsApp's "Editar": only text sent through the bot,
     * during the 15 minutes after sending (WhatsApp's limit). The guest sees it changed, marked as edited.
     */
    public function editMessage(Request $request, $messageId)
    {
        $message = GuestMessage::with('guest.event')->findOrFail($messageId);
        $this->authorizeEvent($message->guest->event, true);
        $validated = $request->validate(['message' => 'required|string|max:2000']);

        if ($message->direction !== 'out' || $message->author !== 'planner') {
            return response()->json(['message' => 'Solo se pueden editar los mensajes escritos desde el panel.'], 422);
        }
        if (!$message->wa_id || !$message->wa_jid || $message->channel === 'cloud') {
            return response()->json(['message' => 'Este mensaje no se puede editar (se envió antes de esta función o por el WhatsApp oficial).'], 422);
        }
        if ($message->created_at->lt(now()->subMinutes(15))) {
            return response()->json(['message' => 'WhatsApp solo permite editar un mensaje durante los 15 minutos siguientes al envío.'], 422);
        }

        $result = \App\Services\WhatsAppGateway::editText($message->wa_jid, $message->wa_id, $validated['message']);
        if (!$result['ok']) {
            return response()->json(['message' => $result['error'] ?? 'No se pudo editar el mensaje.'], 502);
        }

        $message->update(['body' => $validated['message'], 'edited_at' => now()]);
        return response()->json(['message' => 'Mensaje editado.', 'edited' => $message->fresh('user:id,name')]);
    }

    // "Listo": the conversation no longer needs a person
    public function resolve($guestId)
    {
        $guest = Guest::with('event')->findOrFail($guestId);
        $this->authorizeEvent($guest->event);
        $guest->update(['needs_reply' => false, 'unread_messages' => 0]);

        return response()->json(['message' => 'Conversación marcada como resuelta.']);
    }

    // ───────── Admin: storage cleanup ─────────

    public function destroyConversation($guestId)
    {
        $this->requireAdmin();
        $guest = Guest::findOrFail($guestId);

        $deleted = GuestMessage::where('guest_id', $guest->id)->delete();
        $guest->update(['last_message_at' => null, 'unread_messages' => 0, 'needs_reply' => false]);

        return response()->json(['message' => "Se eliminaron {$deleted} mensajes de {$guest->name}.", 'deleted' => $deleted]);
    }

    public function destroyEventMessages($eventId)
    {
        $this->requireAdmin();
        $event = Event::findOrFail($eventId);

        $deleted = GuestMessage::where('event_id', $event->id)->delete();
        Guest::where('event_id', $event->id)->update(['last_message_at' => null, 'unread_messages' => 0, 'needs_reply' => false]);

        return response()->json(['message' => "Se eliminaron {$deleted} mensajes del evento.", 'deleted' => $deleted]);
    }

    /**
     * Storage used by messages, overall and per event (for the cleanup panel).
     */
    public function stats(Request $request)
    {
        $this->requireAdmin();
        $days = max(1, (int) $request->query('older_than_days', 90));
        $sizeExpr = DB::getDriverName() === 'pgsql' ? 'COALESCE(SUM(OCTET_LENGTH(body)), 0)' : 'COALESCE(SUM(LENGTH(body)), 0)';

        $byEvent = GuestMessage::select('event_id', DB::raw('COUNT(*) as messages'), DB::raw("{$sizeExpr} as bytes"), DB::raw('MAX(created_at) as last_at'))
            ->groupBy('event_id')
            ->orderByDesc('messages')
            ->get();
        $events = Event::whereIn('id', $byEvent->pluck('event_id'))->get(['id', 'title', 'couple_names', 'event_date'])->keyBy('id');

        return response()->json([
            'total_messages' => (int) $byEvent->sum('messages'),
            'total_bytes' => (int) $byEvent->sum('bytes'),
            'older_than_days' => $days,
            'older_count' => GuestMessage::where('created_at', '<', now()->subDays($days))->count(),
            'events' => $byEvent->map(fn ($row) => [
                'event_id' => $row->event_id,
                'title' => optional($events->get($row->event_id), fn ($e) => $e->couple_names ?: $e->title) ?? "Evento #{$row->event_id}",
                'event_date' => optional($events->get($row->event_id))->event_date,
                'messages' => (int) $row->messages,
                'bytes' => (int) $row->bytes,
                'last_at' => $row->last_at,
            ])->values(),
        ]);
    }

    // Deletes every message older than N days (all events)
    public function purge(Request $request)
    {
        $this->requireAdmin();
        $validated = $request->validate(['older_than_days' => 'required|integer|min:1|max:3650']);

        $deleted = GuestMessage::where('created_at', '<', now()->subDays($validated['older_than_days']))->delete();

        // Guests left without messages leave the inbox
        Guest::whereNotNull('last_message_at')
            ->whereDoesntHave('messages')
            ->update(['last_message_at' => null, 'unread_messages' => 0, 'needs_reply' => false]);

        return response()->json(['message' => "Se eliminaron {$deleted} mensajes con más de {$validated['older_than_days']} días.", 'deleted' => $deleted]);
    }
}
