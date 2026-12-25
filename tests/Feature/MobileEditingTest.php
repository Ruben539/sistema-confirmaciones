<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What the mobile app sends when guests and the event's timeline are edited from the phone. */
class MobileEditingTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'w']]], 200)]);
        $this->planner = User::factory()->create(['role' => 'planner']);
        $this->event = Event::create([
            'user_id' => $this->planner->id, 'title' => 'Boda', 'couple_names' => 'Ana & Luis', 'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(), 'status' => 'active', 'is_enabled' => true, 'max_guests' => 100,
        ]);
        $this->actingAs($this->planner, 'sanctum');
    }

    private function hostess(): User
    {
        $hostess = User::factory()->create(['role' => 'hostess', 'planner_id' => $this->planner->id]);
        $this->event->hostesses()->attach($hostess->id);
        return $hostess;
    }

    private function add(array $data): Guest
    {
        $id = $this->postJson("/api/events/{$this->event->id}/guests", $data + ['name' => 'María', 'phone' => '0981123456'])->assertCreated()->json('guest.id');
        return Guest::findOrFail($id);
    }

    private function stats(): array
    {
        return $this->getJson("/api/events/{$this->event->id}/guests")->assertOk()->json('stats');
    }

    private function edit(Guest $guest, array $data): Guest
    {
        $this->putJson("/api/guests/{$guest->id}", $data)->assertOk();
        return $guest->fresh();
    }

    public function test_new_guest_keeps_everything_the_app_sent(): void
    {
        $guest = $this->add(['passes' => 2, 'table_number' => 'Mesa 4', 'status' => 'confirmed', 'dietary_restrictions' => 'Sin TACC', 'notes' => 'Padrinos']);

        $this->assertSame([2, 2, 2, 'confirmed', 'Sin TACC', 'Padrinos'], [(int) $guest->passes, (int) $guest->adults, (int) $guest->confirmed_passes, $guest->status, $guest->dietary_restrictions, $guest->notes]);
        $this->assertSame(2, $this->stats()['confirmed_passes']);
        // No QR pass to a phone nobody checked
        Http::assertNothingSent();
    }

    public function test_guest_added_at_the_door_is_inside(): void
    {
        $this->actingAs($this->hostess(), 'sanctum');
        $guest = $this->add(['passes' => 3, 'status' => 'attended', 'table_number' => 'Mesa General']);

        $this->assertSame(['attended', 3, 3], [$guest->status, (int) $guest->confirmed_passes, (int) $guest->attended_people]);
        $this->assertNotNull($guest->attended_at);
        $this->assertSame(3, $this->stats()['attended_passes']);
        Http::assertNothingSent();
    }

    public function test_guest_added_from_the_panel_stays_as_before(): void
    {
        $guest = $this->add(['adults' => 1, 'children' => 2]);
        $this->assertSame(['pending', 3, 0], [$guest->status, (int) $guest->passes, (int) $guest->confirmed_passes]);
        $youth = $this->add(['category' => 'youth', 'phone' => '0981999888']);
        $this->assertSame([0, 1], [(int) $youth->adults, (int) $youth->youth]);
    }

    public function test_changing_the_amount_of_people_changes_the_totals(): void
    {
        $guest = $this->add(['passes' => 2, 'status' => 'confirmed']);

        $guest = $this->edit($guest, ['passes' => 5]);
        $this->assertSame([5, 5, 5], [(int) $guest->passes, (int) $guest->adults, (int) $guest->confirmed_passes]);
        $this->assertSame([5, 5], [$this->stats()['total_passes'], $this->stats()['confirmed_passes']]);

        $guest = $this->edit($guest, ['passes' => 1]);
        $this->assertSame([1, 1], [(int) $guest->passes, (int) $guest->confirmed_passes]);

        // One adult always stays
        $family = $this->add(['adults' => 2, 'youth' => 1, 'children' => 2, 'phone' => '0981999888']);
        $family = $this->edit($family, ['passes' => 3]);
        $this->assertSame([1, 1, 1, 3], [(int) $family->adults, (int) $family->youth, (int) $family->children, (int) $family->passes]);
    }

    public function test_guest_who_confirmed_for_fewer_people_keeps_that_amount(): void
    {
        $guest = $this->add(['passes' => 4]);
        $guest->update(['status' => 'confirmed', 'confirmed_adults' => 2]);

        // Only the notes: nothing else moves
        $guest = $this->edit($guest, ['notes' => 'Padrino', 'passes' => 4]);
        $this->assertSame([4, 2], [(int) $guest->passes, (int) $guest->confirmed_passes]);
        $guest = $this->edit($guest, ['passes' => 6]);
        $this->assertSame([6, 2], [(int) $guest->passes, (int) $guest->confirmed_passes]);
        $guest = $this->edit($guest, ['passes' => 1]);
        $this->assertSame([1, 1], [(int) $guest->passes, (int) $guest->confirmed_passes]);
    }

    public function test_timeline_moments_are_added_edited_and_deleted(): void
    {
        $url = "/api/events/{$this->event->id}/timing/items";
        $this->event->update(['timing' => [
            ['id' => 'a', 'time' => '16:00', 'title' => 'Peinado', 'completed' => true],
            ['time' => '21:00 - 22:00', 'title' => 'Cena'], // old list, without id
            ['id' => 'c', 'time' => '01:00', 'title' => 'Fin'],
        ]]);
        $titles = fn () => array_column($this->event->fresh()->timing, 'title');

        $res = $this->postJson($url, ['time' => '23:30', 'title' => 'Vals', 'description' => null])->assertCreated()
            ->assertJsonPath('item.title', 'Vals')->assertJsonPath('item.completed', false)->assertJsonCount(4, 'timing');
        $id = $res->json('item.id');
        $this->assertSame(['Peinado', 'Cena', 'Vals', 'Fin'], $titles());
        $this->postJson($url, ['time' => '10:00', 'title' => 'Flores'])->assertCreated();
        $this->postJson($url, ['time' => '00:30', 'title' => 'Mesa dulce'])->assertCreated();
        $this->assertSame(['Flores', 'Peinado', 'Cena', 'Vals', 'Mesa dulce', 'Fin'], $titles());

        // A new time moves it; "completed" is kept
        $this->putJson("$url/a", ['time' => '22:15', 'title' => 'Fotos', 'description' => 'Jardín'])->assertOk()
            ->assertJsonPath('item.completed', true)->assertJsonPath('item.description', 'Jardín');
        $this->assertSame(['Flores', 'Cena', 'Fotos', 'Vals', 'Mesa dulce', 'Fin'], $titles());

        $this->deleteJson("$url/$id")->assertOk()->assertJsonCount(5, 'timing');
        $this->deleteJson("$url/timing_1")->assertOk();
        $this->assertSame(['Flores', 'Fotos', 'Mesa dulce', 'Fin'], $titles());
        $this->deleteJson("$url/$id")->assertStatus(410);
        $this->putJson("$url/$id", ['time' => '20:00', 'title' => 'x'])->assertStatus(410);

        $this->postJson($url, ['time' => '20:00'])->assertUnprocessable();
        $this->postJson("$url/c/toggle")->assertOk();
        $this->assertTrue($this->event->fresh()->timing[3]['completed']);
    }

    public function test_only_the_planner_and_admin_edit_the_timeline(): void
    {
        $this->event->update(['timing' => [['id' => 'a', 'time' => '16:00', 'title' => 'Peinado']]]);
        $url = "/api/events/{$this->event->id}/timing/items";
        foreach ([$this->hostess(), User::factory()->create(['role' => 'planner'])] as $user) {
            $this->actingAs($user, 'sanctum');
            $this->postJson($url, ['time' => '20:00', 'title' => 'x'])->assertForbidden();
            $this->putJson("$url/a", ['time' => '20:00', 'title' => 'x'])->assertForbidden();
            $this->deleteJson("$url/a")->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $this->postJson($url, ['time' => '20:00', 'title' => 'x'])->assertCreated();
    }
}
