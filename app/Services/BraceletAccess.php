<?php

namespace App\Services;

use App\Models\Bracelet;
use App\Models\Guest;
use App\Models\GuestActivity;
use App\Models\GuestMember;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Door rules for bracelets: linking a bracelet to a person of an invitation and validating it when scanned.
 * Entering with a bracelet uses GuestCheckIn, so people are counted exactly as with the QR pass.
 */
class BraceletAccess
{
    /**
     * Validates a scanned bracelet. The first scan of a linked bracelet lets that person in;
     * later scans are re-entries (valid, nobody is counted twice).
     *
     * @return array{0: array<string, mixed>, 1: int} The JSON answer and its HTTP status.
     */
    public static function scan(string $code, ?User $user): array
    {
        $bracelet = Bracelet::findByCode($code)?->load(['event', 'guest.members', 'member']);

        if ($bracelet === null) {
            return [self::fail('invalid', '⛔ Pulsera inválida: no pertenece a ningún evento registrado.'), 404];
        }

        $event = $bracelet->event;
        if ($user && !$user->canAccessEvent($event)) {
            return [self::fail('invalid', '⛔ Esta pulsera pertenece a otro evento.'), 403];
        }

        $base = ['bracelet' => self::braceletSummary($bracelet), 'event' => $event];

        if ($bracelet->isRevoked()) {
            $reason = $bracelet->revoked_reason ? ": {$bracelet->revoked_reason}" : '';

            return [self::fail('revoked', "⛔ Pulsera anulada (••••{$bracelet->last4}){$reason}. No permitir el ingreso.", $base), 422];
        }

        if ($bracelet->isAvailable()) {
            return [self::fail('unassigned', "⚠️ Pulsera sin asignar (••••{$bracelet->last4}). Escaneá primero el pase del invitado para vincularla.", $base), 422];
        }

        $guest = $bracelet->guest;
        if ($guest === null) {
            return [self::fail('orphan', "⛔ La invitación de esta pulsera (••••{$bracelet->last4}) ya no existe. No permitir el ingreso.", $base), 422];
        }

        if (!$event->isActive()) {
            return [self::fail('inactive', "⛔ {$event->inactiveReason()} No se pueden acreditar ingresos.", $base), 422];
        }

        if ($guest->status === 'declined') {
            return [self::fail('declined', "⚠️ Invitado Cancelado: {$guest->name} figura como 'No Asistirá'.", $base + ['guest' => $guest]), 422];
        }

        $result = DB::transaction(function () use ($bracelet, $guest) {
            $guest = Guest::whereKey($guest->id)->lockForUpdate()->first();
            $bracelet = Bracelet::whereKey($bracelet->id)->lockForUpdate()->first();

            $reentry = $bracelet->checked_in_at !== null && $guest->status === 'attended';
            $entering = $reentry ? 0 : self::enter($bracelet, $guest);

            $bracelet->forceFill([
                'last_scan_at' => now(),
                'scan_count' => (int) $bracelet->scan_count + 1,
            ])->save();

            return ['reentry' => $reentry, 'entering' => $entering, 'bracelet' => $bracelet, 'guest' => $guest->fresh('members')];
        });

        $bracelet = $result['bracelet']->setRelation('guest', $result['guest']);
        $guest = $result['guest'];
        $person = self::personOf($bracelet, $guest);
        $table = $person['table_number'] ?: 'Sin mesa asignada';

        $message = $result['reentry']
            ? "✅ Pulsera válida: {$person['name']} (ingresó a las " . self::localTime($bracelet->checked_in_at) . ' hs). Mesa: ' . $table . '.'
            : "✅ ¡ENTRADA VÁLIDA! Bienvenido/a {$person['name']}. Mesa: {$table}.";

        return [[
            'success' => true,
            'status' => $result['reentry'] ? 'reentry' : 'success',
            'message' => $message,
            'bracelet' => self::braceletSummary($bracelet),
            'person' => $person,
            'entering' => $result['entering'],
            'inside' => GuestCheckIn::insideCount($guest),
            'group' => GuestCheckIn::groupSize($guest),
            'guest' => $guest,
            'event' => $bracelet->event,
            'table_number' => $table,
        ], 200];
    }

    /**
     * Links an available bracelet to a person of the invitation and lets that person in.
     *
     * @param  string  $personKey  'holder', a companion's id, or 'unnamed' / 'u1', 'u2'... for unnamed companions.
     *
     * @throws DomainException When the bracelet or the person can't be linked.
     */
    public static function link(Bracelet $bracelet, Guest $guest, string $personKey, ?User $user): Bracelet
    {
        if ($bracelet->event_id !== $guest->event_id) {
            throw new DomainException('La pulsera y el invitado son de eventos distintos.');
        }
        if (!$guest->event->isActive()) {
            throw new DomainException("{$guest->event->inactiveReason()} No se pueden vincular pulseras.");
        }
        if ($guest->status === 'declined') {
            throw new DomainException("{$guest->name} figura como 'No Asistirá'.");
        }

        return DB::transaction(function () use ($bracelet, $guest, $personKey) {
            $bracelet = Bracelet::whereKey($bracelet->id)->lockForUpdate()->first();
            $guest = Guest::whereKey($guest->id)->lockForUpdate()->with('members')->first();

            if ($bracelet->isRevoked()) {
                throw new DomainException("La pulsera ••••{$bracelet->last4} está anulada. Usá otra.");
            }
            if (!$bracelet->isAvailable()) {
                $owner = $bracelet->person_name ?: 'otra persona';
                throw new DomainException("La pulsera ••••{$bracelet->last4} ya está vinculada a {$owner}.");
            }

            [$member, $isHolder, $name] = self::resolvePerson($guest, $personKey);
            $bracelet->assignTo($guest, $member, $isHolder, $name);
            GuestActivity::record($guest, 'bracelet_linked', "Pulsera ••••{$bracelet->last4} entregada a {$name}");

            self::enter($bracelet, $guest);

            return $bracelet->fresh(['guest.members', 'member', 'event']);
        });
    }

    /**
     * Everyone of the invitation with the bracelet they wear (null when they don't have one yet).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function peopleWithBracelets(Guest $guest): Collection
    {
        $bracelets = Bracelet::where('guest_id', $guest->id)
            ->where('status', Bracelet::STATUS_ASSIGNED)
            ->orderBy('id')
            ->get();
        $unnamedBracelets = $bracelets->filter(fn (Bracelet $b) => $b->personKind() === 'unnamed')->values();
        $unnamedIndex = 0;

        return GuestCheckIn::people($guest)->map(function (array $person) use ($bracelets, $unnamedBracelets, &$unnamedIndex) {
            $bracelet = match (true) {
                $person['key'] === 'holder' => $bracelets->first(fn (Bracelet $b) => $b->is_holder),
                !empty($person['unnamed']) => $unnamedBracelets->get($unnamedIndex++),
                default => $bracelets->first(fn (Bracelet $b) => (string) $b->guest_member_id === $person['key']),
            };

            return $person + ['bracelet' => $bracelet ? self::braceletSummary($bracelet) : null];
        })->values();
    }

    /**
     * @return array{id: int, last4: string, kind: string, status: string, batch: ?string, person_name: ?string, checked_in_at: ?string}
     */
    public static function braceletSummary(Bracelet $bracelet): array
    {
        return [
            'id' => $bracelet->id,
            'last4' => $bracelet->last4,
            'kind' => $bracelet->kind,
            'status' => $bracelet->status,
            'batch' => $bracelet->batch,
            'person_name' => $bracelet->person_name,
            'checked_in_at' => $bracelet->checked_in_at ? self::localTime($bracelet->checked_in_at) : null,
        ];
    }

    /**
     * Lets the bracelet's person in unless they are already counted inside (for example they came in
     * with the QR pass before getting the bracelet). Returns how many people entered (0 or 1).
     */
    private static function enter(Bracelet $bracelet, Guest $guest): int
    {
        $guest->loadMissing('members');
        $kind = $bracelet->personKind();
        $inside = GuestCheckIn::insideCount($guest);
        $group = GuestCheckIn::groupSize($guest);

        if ($kind === 'holder') {
            $alreadyInside = $guest->holder_attended_at !== null;
            $key = 'holder';
        } elseif ($kind !== 'unnamed') {
            $alreadyInside = $guest->members->firstWhere('id', (int) $kind)?->attended_at !== null;
            $key = $kind;
        } else {
            // Unnamed companions are only counted: this one is already inside when more unnamed people were
            // counted than unnamed bracelets used to enter
            $namedInside = ($guest->holder_attended_at !== null ? 1 : 0)
                + $guest->members->whereNotNull('attended_at')->count();
            $unnamedInside = max(0, $inside - $namedInside);
            $unnamedBraceletsIn = Bracelet::where('guest_id', $guest->id)
                ->where('status', Bracelet::STATUS_ASSIGNED)
                ->where('is_holder', false)
                ->whereNull('guest_member_id')
                ->whereNotNull('checked_in_at')
                ->whereKeyNot($bracelet->id)
                ->count();
            $alreadyInside = $unnamedInside > $unnamedBraceletsIn;
            $key = GuestCheckIn::people($guest)->where('unnamed', true)->firstWhere('inside', false)['key'] ?? 'unnamed';
        }

        $entering = 0;
        if (!$alreadyInside && $inside < $group) {
            $entering = GuestCheckIn::admit($guest, collect([$key]), 1, 'bracelet')['entering'];
            if ($kind === 'holder' && $guest->fresh()->holder_attended_at === null) {
                $guest->forceFill(['holder_attended_at' => now()])->save();
            }
        }

        $bracelet->forceFill(['checked_in_at' => now()])->save();

        return $entering;
    }

    /**
     * @return array{0: ?GuestMember, 1: bool, 2: string} The companion, whether it is the holder, and the name.
     *
     * @throws DomainException
     */
    private static function resolvePerson(Guest $guest, string $personKey): array
    {
        $taken = Bracelet::where('guest_id', $guest->id)->where('status', Bracelet::STATUS_ASSIGNED)->get();

        if ($personKey === 'holder') {
            if ($existing = $taken->first(fn (Bracelet $b) => $b->is_holder)) {
                throw new DomainException("{$guest->name} ya tiene la pulsera ••••{$existing->last4}.");
            }

            return [null, true, $guest->name];
        }

        if ($personKey === 'unnamed' || preg_match('/^u\d+$/', $personKey)) {
            $unnamedPlaces = max(0, GuestCheckIn::groupSize($guest) - 1 - $guest->members->count());
            $unnamedTaken = $taken->filter(fn (Bracelet $b) => $b->personKind() === 'unnamed')->count();
            if ($unnamedTaken >= $unnamedPlaces) {
                throw new DomainException("Todas las personas de la invitación de {$guest->name} ya tienen pulsera.");
            }

            return [null, false, 'Acompañante de ' . $guest->name];
        }

        $member = $guest->members->firstWhere('id', (int) $personKey);
        if ($member === null) {
            throw new DomainException('Esa persona no pertenece a la invitación.');
        }
        if ($existing = $taken->first(fn (Bracelet $b) => $b->guest_member_id === $member->id)) {
            throw new DomainException("{$member->name} ya tiene la pulsera ••••{$existing->last4}.");
        }

        return [$member, false, $member->name];
    }

    /**
     * @return array{name: string, category: ?string, table_number: ?string}
     */
    private static function personOf(Bracelet $bracelet, Guest $guest): array
    {
        $member = $bracelet->guest_member_id ? $guest->members->firstWhere('id', $bracelet->guest_member_id) : null;

        return [
            'name' => $member?->name ?? $bracelet->person_name ?? $guest->name,
            'category' => $member?->category,
            'table_number' => $member?->table_number ?: $guest->table_number,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function fail(string $status, string $message, array $extra = []): array
    {
        return ['success' => false, 'status' => $status, 'message' => $message] + $extra;
    }

    private static function localTime(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone('America/Asuncion')->format('H:i');
    }
}
