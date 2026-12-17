<?php

namespace App\Http\Controllers;

use App\Models\Bracelet;
use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestActivity;
use App\Services\BraceletAccess;
use App\Services\GuestCheckIn;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Access bracelets: printable batches (blank or personalized), handing them out at the door and
 * validating attendance when they are scanned. Hostesses can only use the door endpoints (see EnforceRoleAccess).
 */
class BraceletController extends Controller
{
    // Upper limit of bracelets per event, so a typo can't create thousands of codes
    private const MAX_PER_EVENT = 3000;

    public function index(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event)) {
            return $denied;
        }

        $bracelets = Bracelet::with('guest:id,name,table_number', 'member:id,name,table_number')
            ->where('event_id', $event->id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'mode' => $event->bracelet_mode ?? Bracelet::MODE_NONE,
            'summary' => [
                'total' => $bracelets->count(),
                'available' => $bracelets->where('status', Bracelet::STATUS_AVAILABLE)->count(),
                'assigned' => $bracelets->where('status', Bracelet::STATUS_ASSIGNED)->count(),
                'checked_in' => $bracelets->where('status', Bracelet::STATUS_ASSIGNED)->whereNotNull('checked_in_at')->count(),
                'revoked' => $bracelets->where('status', Bracelet::STATUS_REVOKED)->count(),
            ],
            'batches' => $bracelets->groupBy(fn (Bracelet $b) => $b->batch ?? 'Sin lote')
                ->map(fn ($items, $batch) => [
                    'batch' => $batch,
                    'kind' => $items->first()->kind,
                    'total' => $items->count(),
                    'available' => $items->where('status', Bracelet::STATUS_AVAILABLE)->count(),
                    'assigned' => $items->where('status', Bracelet::STATUS_ASSIGNED)->count(),
                    'revoked' => $items->where('status', Bracelet::STATUS_REVOKED)->count(),
                    'created_at' => $items->min('created_at')?->toIso8601String(),
                ])
                ->values(),
            'bracelets' => $bracelets->map(fn (Bracelet $b) => BraceletAccess::braceletSummary($b) + [
                'guest' => $b->guest ? ['id' => $b->guest->id, 'name' => $b->guest->name] : null,
                'table_number' => $b->member?->table_number ?: $b->guest?->table_number,
                'scan_count' => $b->scan_count,
                'revoked_reason' => $b->revoked_reason,
            ])->values(),
        ]);
    }

    public function updateSettings(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event, true)) {
            return $denied;
        }

        $validated = $request->validate([
            'mode' => ['required', Rule::in(Bracelet::MODES)],
        ]);

        $event->update(['bracelet_mode' => $validated['mode']]);

        return response()->json([
            'message' => $event->usesBracelets() ? 'Pulseras de acceso activadas.' : 'Pulseras desactivadas para este evento.',
            'mode' => $event->bracelet_mode,
        ]);
    }

    /**
     * Blank bracelets: printed ahead and linked to each person at the door.
     */
    public function storeBatch(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event, true, true)) {
            return $denied;
        }

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1|max:500',
            'batch' => 'nullable|string|max:60',
        ]);
        $quantity = (int) $validated['quantity'];

        if ($denied = $this->checkLimit($event, $quantity)) {
            return $denied;
        }

        $batch = trim((string) ($validated['batch'] ?? '')) ?: 'LOTE-' . now()->setTimezone('America/Asuncion')->format('Ymd-Hi');

        $printable = DB::transaction(function () use ($event, $quantity, $batch) {
            $list = [];
            for ($i = 0; $i < $quantity; $i++) {
                [$bracelet, $code] = Bracelet::generate($event, $batch);
                $list[] = $this->printable($bracelet, $code);
            }

            return $list;
        });

        return response()->json([
            'message' => "Se generaron {$quantity} pulseras en el lote «{$batch}».",
            'document' => $this->document($event, $batch, $this->numbered($printable)),
        ], 201);
    }

    /**
     * One bracelet per person of the confirmed invitations, already linked and with their name.
     * Running it again only creates the ones still missing (new confirmations).
     */
    public function storePersonalized(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event, true, true)) {
            return $denied;
        }

        $validated = $request->validate([
            'guest_ids' => 'nullable|array|max:1000',
            'guest_ids.*' => 'integer',
            'batch' => 'nullable|string|max:60',
        ]);

        $guests = Guest::with('members')
            ->where('event_id', $event->id)
            ->whereIn('status', ['confirmed', 'attended'])
            ->when(!empty($validated['guest_ids']), fn ($query) => $query->whereIn('id', $validated['guest_ids']))
            ->get();

        // People of each invitation (as many as confirmed) that don't wear a bracelet yet
        $pending = $guests->flatMap(fn (Guest $guest) => BraceletAccess::peopleWithBracelets($guest)
            ->take($guest->groupSize())
            ->filter(fn (array $person) => $person['bracelet'] === null)
            ->map(fn (array $person) => ['guest' => $guest, 'person' => $person]));

        if ($pending->isEmpty()) {
            return response()->json(['message' => 'Todas las personas confirmadas ya tienen su pulsera.'], 422);
        }
        if ($denied = $this->checkLimit($event, $pending->count())) {
            return $denied;
        }

        $batch = trim((string) ($validated['batch'] ?? '')) ?: 'NOMINALES-' . now()->setTimezone('America/Asuncion')->format('Ymd-Hi');

        $printable = DB::transaction(function () use ($event, $pending, $batch) {
            return $pending->map(function (array $item) use ($event, $batch) {
                /** @var Guest $guest */
                $guest = $item['guest'];
                $person = $item['person'];
                [$bracelet, $code] = Bracelet::generate($event, $batch, Bracelet::KIND_PERSONALIZED);

                $isHolder = $person['key'] === 'holder';
                $member = !$isHolder && empty($person['unnamed']) ? $guest->members->firstWhere('id', (int) $person['key']) : null;
                $name = $isHolder || $member ? $person['name'] : 'Acompañante de ' . $guest->name;
                $bracelet->assignTo($guest, $member, $isHolder, $name);

                return $this->printable($bracelet, $code, $guest, $person['table_number']);
            })->all();
        });

        // Printed by table, then by invitation, so they are easy to hand out
        $sorted = collect($printable)->sortBy([
            fn ($a, $b) => strnatcasecmp((string) ($a['table_number'] ?? 'zzz'), (string) ($b['table_number'] ?? 'zzz')),
            fn ($a, $b) => strcasecmp((string) $a['guest_name'], (string) $b['guest_name']),
        ])->values()->all();

        return response()->json([
            'message' => 'Se generaron ' . count($sorted) . " pulseras nominales en el lote «{$batch}».",
            'document' => $this->document($event, $batch, $this->numbered($sorted)),
        ], 201);
    }

    /**
     * Codes to print again: a whole batch or some bracelets. Revoked ones are never printed.
     */
    public function print(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event)) {
            return $denied;
        }

        $validated = $request->validate([
            'batch' => 'nullable|string|max:60|required_without:ids',
            'ids' => 'nullable|array|max:1000|required_without:batch',
            'ids.*' => 'integer',
        ]);

        $bracelets = Bracelet::with('guest', 'member')
            ->where('event_id', $event->id)
            ->where('status', '!=', Bracelet::STATUS_REVOKED)
            ->when($validated['batch'] ?? null, fn ($query, $batch) => $query->where('batch', $batch))
            ->when($validated['ids'] ?? null, fn ($query, $ids) => $query->whereIn('id', $ids))
            ->orderBy('id')
            ->get();

        if ($bracelets->isEmpty()) {
            return response()->json(['message' => 'No hay pulseras para imprimir con ese filtro.'], 422);
        }

        $printable = $bracelets->map(fn (Bracelet $b) => $this->printable(
            $b,
            (string) $b->code_encrypted,
            $b->guest,
            $b->member?->table_number ?: $b->guest?->table_number,
        ))->all();

        return response()->json([
            'document' => $this->document($event, $validated['batch'] ?? 'Reimpresión', $this->numbered($printable)),
        ]);
    }

    /**
     * Door: who of the invitation is here and which bracelet each one wears (nothing is checked in).
     */
    public function lookup(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event)) {
            return $denied;
        }

        $validated = $request->validate([
            'pass' => 'nullable|string|max:255|required_without:guest_id',
            'guest_id' => 'nullable|integer|required_without:pass',
        ]);

        $guest = $this->findGuest($event, $validated);
        if ($guest === null) {
            return response()->json([
                'status' => 'invalid',
                'message' => '⛔ El pase no corresponde a ningún invitado de este evento.',
            ], 404);
        }

        return response()->json($this->guestAtDoor($guest));
    }

    /**
     * Door: hands a bracelet to a person of the invitation and lets them in.
     */
    public function link(Request $request, $eventId): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        if ($denied = $this->authorizeEvent($event, true)) {
            return $denied;
        }

        $validated = $request->validate([
            'guest_id' => 'required|integer',
            'person' => 'required|string|max:20',
            'code' => 'required|string|max:255',
        ]);

        $guest = Guest::with('event', 'members')->where('event_id', $event->id)->find($validated['guest_id']);
        if ($guest === null) {
            return response()->json(['message' => 'El invitado no pertenece a este evento.'], 404);
        }

        $bracelet = Bracelet::findByCode($validated['code']);
        if ($bracelet === null || $bracelet->event_id !== $event->id) {
            return response()->json([
                'status' => 'invalid',
                'message' => '⛔ Esa pulsera no pertenece a este evento.',
            ], 422);
        }

        try {
            $bracelet = BraceletAccess::link($bracelet, $guest, $validated['person'], Auth::user());
        } catch (DomainException $exception) {
            return response()->json(['status' => 'rejected', 'message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => "✅ Pulsera ••••{$bracelet->last4} entregada a {$bracelet->person_name}.",
            'bracelet' => BraceletAccess::braceletSummary($bracelet),
        ] + $this->guestAtDoor($bracelet->guest));
    }

    /**
     * Door: validates a scanned bracelet (first scan = entry, later = re-entry).
     */
    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => 'required|string|max:255']);

        [$payload, $status] = BraceletAccess::scan($validated['code'], Auth::user());

        return response()->json($payload, $status);
    }

    /**
     * Linked to the wrong person: back to stock. The check-in is not undone.
     */
    public function unlink($id): JsonResponse
    {
        $bracelet = Bracelet::with('event', 'guest')->findOrFail($id);
        if ($denied = $this->authorizeEvent($bracelet->event, true)) {
            return $denied;
        }
        if (!$bracelet->isAssigned()) {
            return response()->json(['message' => 'La pulsera no está vinculada a nadie.'], 422);
        }

        $guest = $bracelet->guest;
        $name = $bracelet->person_name;
        $bracelet->unlink();
        if ($guest) {
            GuestActivity::record($guest, 'bracelet_unlinked', "Se desvinculó la pulsera ••••{$bracelet->last4} de {$name}");
        }

        return response()->json(['message' => "Pulsera ••••{$bracelet->last4} desvinculada: vuelve a estar disponible."]);
    }

    /**
     * Lost or broken: never valid again.
     */
    public function revoke(Request $request, $id): JsonResponse
    {
        $bracelet = Bracelet::with('event', 'guest')->findOrFail($id);
        if ($denied = $this->authorizeEvent($bracelet->event, true)) {
            return $denied;
        }
        if ($bracelet->isRevoked()) {
            return response()->json(['message' => 'La pulsera ya estaba anulada.'], 422);
        }

        $validated = $request->validate(['reason' => 'nullable|string|max:120']);
        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'Anulada';

        $bracelet->revoke($reason, Auth::user());
        if ($bracelet->guest) {
            GuestActivity::record($bracelet->guest, 'bracelet_revoked', "Pulsera ••••{$bracelet->last4} anulada ({$reason})");
        }

        return response()->json(['message' => "Pulsera ••••{$bracelet->last4} anulada."]);
    }

    /**
     * Same isolation as the guest list: planner her events, hostess the assigned ones, admin all.
     */
    private function authorizeEvent(Event $event, bool $requireActive = false, bool $requireBracelets = false): ?JsonResponse
    {
        $user = Auth::user();
        if ($user && !$user->canAccessEvent($event)) {
            return response()->json(['message' => 'Acceso denegado: No tenés permisos para gestionar este evento.'], 403);
        }
        if ($requireActive && !$event->isActive()) {
            return response()->json(['message' => "Acceso denegado: {$event->inactiveReason()} El evento está en modo solo lectura."], 403);
        }
        if ($requireBracelets && !$event->usesBracelets()) {
            return response()->json(['message' => 'Activá las pulseras de acceso para este evento primero.'], 422);
        }

        return null;
    }

    private function checkLimit(Event $event, int $adding): ?JsonResponse
    {
        $current = Bracelet::where('event_id', $event->id)->count();
        if ($current + $adding > self::MAX_PER_EVENT) {
            return response()->json([
                'message' => 'Un evento puede tener hasta ' . self::MAX_PER_EVENT . " pulseras (ya tiene {$current}).",
            ], 422);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function findGuest(Event $event, array $validated): ?Guest
    {
        $query = Guest::with('event', 'members')->where('event_id', $event->id);
        if (!empty($validated['guest_id'])) {
            return $query->find($validated['guest_id']);
        }

        // Same cleanup as the QR pass check-in: a scanned confirmation URL ends with the token
        $pass = trim((string) $validated['pass']);
        if (str_contains($pass, '/confirmar/')) {
            $pass = substr($pass, strrpos($pass, '/') + 1);
        }

        return $query->where('token', $pass)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function guestAtDoor(Guest $guest): array
    {
        $guest->unsetRelation('members');
        $people = BraceletAccess::peopleWithBracelets($guest);

        return [
            'guest' => [
                'id' => $guest->id,
                'name' => $guest->name,
                'status' => $guest->status,
                'table_number' => $guest->table_number,
                'group' => GuestCheckIn::groupSize($guest),
                'inside' => GuestCheckIn::insideCount($guest),
            ],
            'people' => $people,
            'can_enter' => $guest->status !== 'declined',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printable(Bracelet $bracelet, string $code, ?Guest $guest = null, ?string $table = null): array
    {
        return [
            'id' => $bracelet->id,
            'code' => $code,
            'last4' => $bracelet->last4,
            'kind' => $bracelet->kind,
            'batch' => $bracelet->batch,
            'person_name' => $bracelet->person_name,
            'guest_name' => $guest?->name,
            'table_number' => $table,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function numbered(array $items): array
    {
        return array_map(fn ($item, $i) => $item + ['number' => $i + 1], $items, array_keys($items));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function document(Event $event, string $batch, array $items): array
    {
        return [
            'event' => [
                'title' => $event->couple_names ?: $event->title,
                'event_type' => $event->event_type,
                'event_date' => $event->event_date,
                'primary_color' => $event->invitation_styles['primary_color'] ?? null,
            ],
            'batch' => $batch,
            'items' => $items,
        ];
    }
}
