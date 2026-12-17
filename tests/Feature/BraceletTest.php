<?php

namespace Tests\Feature;

use App\Models\Bracelet;
use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Access bracelets: batches, handing them out at the door and validating attendance.
 */
class BraceletTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-12 20:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function planner(): User
    {
        return User::factory()->create(['role' => 'planner', 'is_active' => true]);
    }

    private function hostess(User $planner, Event $event): User
    {
        $hostess = User::factory()->create(['role' => 'hostess', 'planner_id' => $planner->id, 'is_active' => true]);
        $hostess->hostessEvents()->attach($event->id);

        return $hostess;
    }

    private function event(User $planner, string $mode = Bracelet::MODE_ACCESS): Event
    {
        $event = Event::create(['title' => 'Boda', 'couple_names' => 'Sofía & Mateo', 'event_date' => '2026-12-12']);
        $event->forceFill(['user_id' => $planner->id, 'is_enabled' => true, 'status' => 'active', 'bracelet_mode' => $mode])->save();

        return $event->fresh();
    }

    private function guest(Event $event, array $attrs = []): Guest
    {
        return Guest::create(array_merge([
            'event_id' => $event->id,
            'name' => 'Ana Pérez',
            'phone' => '0981000111',
            'adults' => 1,
            'status' => 'confirmed',
            'table_number' => 'Mesa 1',
        ], $attrs));
    }

    /**
     * @return array<int, string> Printed codes of a new blank batch.
     */
    private function blankBatch(User $user, Event $event, int $quantity): array
    {
        $response = $this->actingAs($user)
            ->postJson("/api/events/{$event->id}/bracelets/batch", ['quantity' => $quantity, 'batch' => 'Puerta'])
            ->assertCreated();

        return array_column($response->json('document.items'), 'code');
    }

    public function test_planner_turns_bracelets_on_and_generates_a_blank_batch(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner, Bracelet::MODE_NONE);

        $this->actingAs($planner)->postJson("/api/events/{$event->id}/bracelets/batch", ['quantity' => 3])
            ->assertStatus(422);

        $this->actingAs($planner)->putJson("/api/events/{$event->id}/bracelets/settings", ['mode' => 'access'])
            ->assertOk()
            ->assertJsonPath('mode', 'access');

        $codes = $this->blankBatch($planner, $event, 3);

        $this->assertCount(3, $codes);
        $this->assertCount(3, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^PUL-[A-Z2-9]{28}$/', $code);
        }
        // The code is never stored in clear
        $this->assertSame(0, DB::table('bracelets')->whereIn('code_encrypted', $codes)->count());

        $this->actingAs($planner)->getJson("/api/events/{$event->id}/bracelets")
            ->assertOk()
            ->assertJsonPath('summary.available', 3)
            ->assertJsonPath('batches.0.batch', 'Puerta')
            ->assertJsonMissingPath('bracelets.0.code');
    }

    public function test_hostess_hands_out_bracelets_but_cannot_generate_or_print(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        $hostess = $this->hostess($planner, $event);
        [$code] = $this->blankBatch($planner, $event, 1);
        $guest = $this->guest($event);

        $this->actingAs($hostess)->postJson("/api/events/{$event->id}/bracelets/batch", ['quantity' => 1])->assertForbidden();
        $this->actingAs($hostess)->postJson("/api/events/{$event->id}/bracelets/print", ['batch' => 'Puerta'])->assertForbidden();

        $this->actingAs($hostess)->postJson("/api/events/{$event->id}/bracelets/lookup", ['pass' => $guest->token])
            ->assertOk()
            ->assertJsonPath('people.0.key', 'holder')
            ->assertJsonPath('people.0.bracelet', null);

        $this->actingAs($hostess)
            ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('people.0.bracelet.last4', substr($code, -4));

        $guest->refresh();
        $this->assertSame('attended', $guest->status);
        $this->assertSame(1, (int) $guest->attended_people);
        $this->assertNotNull($guest->holder_attended_at);
    }

    public function test_scanning_a_linked_bracelet_is_a_valid_reentry_and_never_counts_twice(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$code] = $this->blankBatch($planner, $event, 1);
        $guest = $this->guest($event);

        $this->actingAs($planner)
            ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $code])
            ->assertOk();

        // Lower case and spaces from a hand-typed code are fine
        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => ' ' . strtolower($code) . ' '])
            ->assertOk()
            ->assertJsonPath('status', 'reentry')
            ->assertJsonPath('person.name', 'Ana Pérez')
            ->assertJsonPath('table_number', 'Mesa 1')
            ->assertJsonPath('inside', 1);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $code])->assertOk();

        $this->assertSame(1, (int) $guest->fresh()->attended_people);
        $this->assertSame(2, Bracelet::first()->scan_count);
    }

    public function test_group_gets_one_bracelet_per_person_and_people_who_came_with_the_pass_are_not_counted_again(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$holderCode, $memberCode, $unnamedCode, $extraCode] = $this->blankBatch($planner, $event, 4);
        $guest = $this->guest($event, ['adults' => 3]);
        $member = $guest->members()->create(['event_id' => $event->id, 'name' => 'Carlos', 'category' => 'adult', 'table_number' => 'Mesa 2']);

        // Carlos already went in with the QR pass
        $this->actingAs($planner)
            ->postJson('/api/check-in/scan', ['token' => $guest->token, 'members' => [(string) $member->id]])
            ->assertOk();

        $link = fn (string $person, string $code) => $this->actingAs($planner)
            ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => $person, 'code' => $code]);

        $link((string) $member->id, $memberCode)->assertOk();
        $this->assertSame(1, (int) $guest->fresh()->attended_people);

        $link('holder', $holderCode)->assertOk();
        $link('unnamed', $unnamedCode)->assertOk()
            ->assertJsonPath('guest.inside', 3)
            ->assertJsonPath('people.2.bracelet.last4', substr($unnamedCode, -4));

        // Nobody left without a bracelet, and nobody gets two
        $link('unnamed', $extraCode)->assertStatus(422);
        $link('holder', $extraCode)->assertStatus(422);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $memberCode])
            ->assertOk()
            ->assertJsonPath('person.name', 'Carlos')
            ->assertJsonPath('table_number', 'Mesa 2');

        $this->assertSame(3, (int) $guest->fresh()->attended_people);
    }

    public function test_personalized_bracelets_cover_only_confirmed_people_and_let_them_in_when_scanned(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        $couple = $this->guest($event, ['name' => 'Luis Gómez', 'adults' => 2, 'table_number' => 'Mesa 2']);
        $this->guest($event, ['name' => 'Pendiente', 'phone' => '0981000222', 'status' => 'pending']);
        $this->guest($event, ['name' => 'Rosa', 'phone' => '0981000333', 'table_number' => 'Mesa 1']);

        $items = $this->actingAs($planner)->postJson("/api/events/{$event->id}/bracelets/personalized")
            ->assertCreated()
            ->json('document.items');

        $this->assertSame(['Rosa', 'Luis Gómez', 'Acompañante de Luis Gómez'], array_column($items, 'person_name'));
        $this->assertSame([1, 2, 3], array_column($items, 'number'));

        // Already covered: running it again creates nothing
        $this->actingAs($planner)->postJson("/api/events/{$event->id}/bracelets/personalized")->assertStatus(422);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $items[1]['code']])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('entering', 1)
            ->assertJsonPath('group', 2);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $items[2]['code']])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('inside', 2);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $items[1]['code']])
            ->assertJsonPath('status', 'reentry');
        $this->assertSame(2, (int) $couple->fresh()->attended_people);
    }

    public function test_the_app_pass_scanner_also_validates_bracelets(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        $guest = $this->guest($event);
        $code = $this->actingAs($planner)->postJson("/api/events/{$event->id}/bracelets/personalized")->json('document.items.0.code');

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $code])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'success');

        $this->assertSame('attended', $guest->fresh()->status);
    }

    public function test_blank_revoked_and_foreign_bracelets_are_rejected(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$blankCode, $lostCode] = $this->blankBatch($planner, $event, 2);
        $guest = $this->guest($event);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $blankCode])
            ->assertStatus(422)
            ->assertJsonPath('status', 'unassigned');

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => 'PUL-NOEXISTE'])
            ->assertNotFound();

        $lost = Bracelet::findByCode($lostCode);
        $this->actingAs($planner)->postJson("/api/bracelets/{$lost->id}/revoke", ['reason' => 'Perdida'])->assertOk();
        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $lostCode])
            ->assertStatus(422)
            ->assertJsonPath('status', 'revoked');
        $this->actingAs($planner)
            ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $lostCode])
            ->assertStatus(422);

        // Staff of another event can't use these bracelets
        $otherPlanner = $this->planner();
        $otherEvent = $this->event($otherPlanner);
        $this->actingAs($otherPlanner)->postJson('/api/bracelets/scan', ['code' => $blankCode])->assertForbidden();
        $this->actingAs($otherPlanner)
            ->postJson("/api/events/{$otherEvent->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $blankCode])
            ->assertNotFound();
    }

    public function test_unlinking_returns_the_bracelet_to_stock_and_undoing_the_check_in_resets_bracelets(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$code] = $this->blankBatch($planner, $event, 1);
        $guest = $this->guest($event);
        $link = fn () => $this->actingAs($planner)
            ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $code]);

        $link()->assertOk();
        $bracelet = Bracelet::findByCode($code);
        $this->actingAs($planner)->postJson("/api/bracelets/{$bracelet->id}/unlink")->assertOk();
        $this->assertTrue($bracelet->fresh()->isAvailable());

        $link()->assertOk();
        $this->actingAs($planner)->putJson("/api/guests/{$guest->id}", ['status' => 'confirmed'])->assertOk();
        $this->assertNull($bracelet->fresh()->checked_in_at);

        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('status', 'success');
        $this->assertSame('attended', $guest->fresh()->status);
    }

    public function test_merging_invitations_keeps_the_bracelets_of_both(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$codeA, $codeB] = $this->blankBatch($planner, $event, 2);
        $ana = $this->guest($event);
        $pedro = $this->guest($event, ['name' => 'Pedro', 'phone' => '0981000999']);

        foreach ([[$ana, $codeA], [$pedro, $codeB]] as [$guest, $code]) {
            $this->actingAs($planner)
                ->postJson("/api/events/{$event->id}/bracelets/link", ['guest_id' => $guest->id, 'person' => 'holder', 'code' => $code])
                ->assertOk();
        }

        $this->actingAs($planner)
            ->postJson("/api/events/{$event->id}/guests/merge", ['guest_ids' => [$ana->id, $pedro->id], 'total' => 2])
            ->assertOk();

        $this->assertSame(2, Bracelet::where('guest_id', $ana->id)->where('status', 'assigned')->count());
        $this->assertSame(1, Bracelet::where('guest_id', $ana->id)->where('is_holder', true)->count());
        $this->actingAs($planner)->postJson('/api/bracelets/scan', ['code' => $codeB])
            ->assertOk()
            ->assertJsonPath('person.name', 'Pedro');
    }

    public function test_reprinting_a_batch_skips_revoked_bracelets(): void
    {
        $planner = $this->planner();
        $event = $this->event($planner);
        [$keep, $lost] = $this->blankBatch($planner, $event, 2);
        $this->actingAs($planner)->postJson('/api/bracelets/' . Bracelet::findByCode($lost)->id . '/revoke')->assertOk();

        $this->actingAs($planner)->postJson("/api/events/{$event->id}/bracelets/print", ['batch' => 'Puerta'])
            ->assertOk()
            ->assertJsonCount(1, 'document.items')
            ->assertJsonPath('document.items.0.code', $keep);
    }
}
