<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Door check-in with the guest's QR pass (POST /api/check-in/scan), used by the mobile app.
 */
class CheckInTest extends TestCase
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

    private function event(User $planner, array $attrs = []): Event
    {
        $event = Event::create(array_merge([
            'title' => 'Boda',
            'couple_names' => 'Sofía & Mateo',
            'event_date' => '2026-12-12',
        ], $attrs));
        $event->forceFill(['user_id' => $planner->id, 'is_enabled' => true, 'status' => 'active'])->save();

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
        ], $attrs));
    }

    public function test_single_guest_enters_and_the_pass_cannot_be_used_twice(): void
    {
        $planner = $this->planner();
        $guest = $this->guest($this->event($planner));

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('entering', 1)
            ->assertJsonPath('inside', 1);

        $guest->refresh();
        $this->assertSame('attended', $guest->status);
        $this->assertSame(1, (int) $guest->attended_people);

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertStatus(409)
            ->assertJsonPath('status', 'already_used');
    }

    public function test_a_scanned_link_with_the_confirmation_url_is_accepted(): void
    {
        $planner = $this->planner();
        $guest = $this->guest($this->event($planner));

        $this->actingAs($planner)
            ->postJson('/api/check-in/scan', ['qr_data' => "https://example.test/confirmar/{$guest->token}"])
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_declined_guest_cannot_enter(): void
    {
        $planner = $this->planner();
        $guest = $this->guest($this->event($planner), ['status' => 'declined']);

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertStatus(422)
            ->assertJsonPath('status', 'declined');
    }

    public function test_staff_of_another_event_cannot_accredit(): void
    {
        $guest = $this->guest($this->event($this->planner()));
        $otherPlanner = $this->planner();

        $this->actingAs($otherPlanner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertForbidden();

        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public function test_group_lists_everyone_and_enters_in_parts(): void
    {
        $planner = $this->planner();
        $guest = $this->guest($this->event($planner), ['adults' => 3]);
        $member = $guest->members()->create(['event_id' => $guest->event_id, 'name' => 'Carlos', 'category' => 'adult']);

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token, 'partial' => true])
            ->assertOk()
            ->assertJsonPath('status', 'ask_people')
            ->assertJsonPath('group', 3)
            ->assertJsonPath('people.0.key', 'holder')
            ->assertJsonPath('people.1.key', (string) $member->id)
            ->assertJsonPath('people.2.key', 'u1')
            ->assertJsonPath('people.2.name', 'Acompañante 2');

        $this->actingAs($planner)
            ->postJson('/api/check-in/scan', ['token' => $guest->token, 'members' => ['holder', (string) $member->id]])
            ->assertOk()
            ->assertJsonPath('entering', 2)
            ->assertJsonPath('inside', 2);

        $guest->refresh();
        $this->assertNotNull($guest->holder_attended_at);
        $this->assertNotNull($member->fresh()->attended_at);

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertOk()
            ->assertJsonPath('entering', 1)
            ->assertJsonPath('inside', 3);

        $this->actingAs($planner)->postJson('/api/check-in/scan', ['token' => $guest->token])
            ->assertStatus(409);
    }
}
