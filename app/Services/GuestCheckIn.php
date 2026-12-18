<?php

namespace App\Services;

use App\Models\Guest;
use App\Models\GuestActivity;
use Illuminate\Support\Collection;

/**
 * Who of an invitation is inside and letting people in. Shared by the QR pass check-in and the bracelets,
 * so both count people the same way.
 *
 * People of an invitation are identified by a key: 'holder', the id of a named companion (guest_members)
 * or 'u1', 'u2'... for companions without a name. Those are only counted: the first ones are "inside".
 */
class GuestCheckIn
{
    /**
     * At the door the whole invitation counts, even if the holder confirmed fewer people.
     */
    public static function groupSize(Guest $guest): int
    {
        return max($guest->groupSize(), (int) $guest->passes);
    }

    public static function insideCount(Guest $guest): int
    {
        if ($guest->status !== 'attended') {
            return 0;
        }

        return (int) $guest->attended_people > 0 ? (int) $guest->attended_people : self::groupSize($guest);
    }

    /**
     * Everyone of the invitation, also the companions without a name loaded ("Acompañante 3").
     *
     * @return Collection<int, array{key: string, name: string, category: ?string, table_number: ?string, inside: bool, unnamed?: bool}>
     */
    public static function people(Guest $guest): Collection
    {
        $guest->loadMissing('members');
        $group = self::groupSize($guest);
        $inside = self::insideCount($guest);

        $people = collect([[
            'key' => 'holder',
            'name' => $guest->name,
            'document_number' => $guest->document_number,
            'category' => null,
            'table_number' => $guest->table_number,
            'inside' => $inside > 0 && ($guest->holder_attended_at !== null || $guest->members->isEmpty()),
        ]])->concat($guest->members->map(fn ($member) => [
            'key' => (string) $member->id,
            'name' => $member->name,
            'document_number' => $member->document_number,
            'category' => $member->category,
            'table_number' => $member->table_number ?: $guest->table_number,
            'inside' => $member->attended_at !== null,
        ]))->values();

        $unnamed = max(0, $group - $people->count());
        $unnamedInside = max(0, $inside - $people->where('inside', true)->count());
        for ($i = 1; $i <= $unnamed; $i++) {
            $people->push([
                'key' => "u{$i}",
                'name' => 'Acompañante ' . $people->count(),
                'category' => null,
                'table_number' => $guest->table_number,
                'inside' => $i <= $unnamedInside,
                'unnamed' => true,
            ]);
        }

        return $people;
    }

    /**
     * Lets people of the invitation in. With no keys and no count, everyone still outside enters.
     *
     * @param  Collection<int, string>  $chosen  Keys from people() of who is entering now.
     * @param  int|null  $count  How many are entering, when the app only asks for a number.
     * @param  string  $via  Origin for the guest history ('scan' = QR pass, 'bracelet').
     * @return array{entering: int, names: Collection<int, string>, inside: int, group: int}
     */
    public static function admit(Guest $guest, Collection $chosen, ?int $count = null, string $via = 'scan'): array
    {
        $group = self::groupSize($guest);
        $inside = self::insideCount($guest);
        $remaining = max(0, $group - $inside);
        $people = self::people($guest);
        $chosen = $chosen->map(fn ($key) => (string) $key);

        $entering = $count === null && $chosen->isEmpty()
            ? $remaining
            : max(1, min($remaining, $count ?? $chosen->count()));

        // Named people going in: the ones chosen, or everyone still outside when the whole rest enters
        $enteringKeys = ($chosen->isEmpty() && $entering === $remaining)
            ? $people->where('inside', false)->pluck('key')
            : $chosen->intersect($people->where('inside', false)->pluck('key'))->take($entering);
        $memberIds = $enteringKeys
            ->reject(fn ($key) => $key === 'holder' || str_starts_with($key, 'u'))
            ->map(fn ($key) => (int) $key)
            ->values();

        $nowLocal = now()->setTimezone('America/Asuncion');
        if ($memberIds->isNotEmpty()) {
            $guest->members()->whereIn('id', $memberIds)->whereNull('attended_at')->update(['attended_at' => $nowLocal]);
        }
        GuestActivity::withContext(['via' => $via], fn () => $guest->update(array_filter([
            'status' => 'attended',
            'attended_at' => $guest->attended_at ?? $nowLocal,
            'attended_people' => $inside + $entering,
            'holder_attended_at' => $enteringKeys->contains('holder') ? $nowLocal : null,
        ], fn ($value) => $value !== null)));
        $guest->unsetRelation('members');

        return [
            'entering' => $entering,
            'names' => $people->whereIn('key', $enteringKeys->all())->pluck('name')->values(),
            'inside' => $inside + $entering,
            'group' => $group,
        ];
    }
}
