<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventChangesTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;
    private Event $event;
    private Guest $guest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planner = User::factory()->create(['role' => 'planner']);
        $this->event = Event::create([
            'user_id' => $this->planner->id,
            'title' => 'Quince Rihana',
            'couple_names' => 'Rihana Ruiz',
            'event_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
            'is_enabled' => true,
        ]);
        $this->guest = Guest::create([
            'event_id' => $this->event->id,
            'name' => 'Carmen Casco',
            'phone' => '595993305106',
            'adults' => 0,
            'youth' => 1,
            'status' => 'pending',
        ]);
    }

    private function changes(): array
    {
        return $this->actingAs($this->planner, 'sanctum')
            ->getJson("/api/events/{$this->event->id}/changes")
            ->assertOk()
            ->json();
    }

    public function test_versions_change_only_when_something_changes(): void
    {
        $first = $this->changes();
        $this->assertSame($first, $this->changes());

        // A guest confirms / sends the ID number: the guest list changes, the conversations don't
        $this->travel(2)->seconds();
        $this->guest->update(['document_number' => '7029517']);
        $second = $this->changes();
        $this->assertNotSame($first['guests'], $second['guests']);
        $this->assertSame($first['messages'], $second['messages']);

        // A new message: the conversations change
        GuestMessage::logOutgoing($this->guest, '¡Hola Carmen! Te invitamos…');
        $third = $this->changes();
        $this->assertNotSame($second['messages'], $third['messages']);

        // Deleted guest (count changes even if the latest update stays the same)
        Guest::create(['event_id' => $this->event->id, 'name' => 'Otro', 'phone' => '595981000000']);
        $withOther = $this->changes();
        Guest::where('name', 'Otro')->delete();
        $this->assertNotSame($withOther['guests'], $this->changes()['guests']);
    }

    public function test_unread_count_is_reported(): void
    {
        $this->guest->update(['unread_messages' => 3]);
        $this->assertSame(3, $this->changes()['unread']);
    }

    public function test_other_planners_cannot_read_the_event(): void
    {
        $other = User::factory()->create(['role' => 'planner']);
        $this->actingAs($other, 'sanctum')
            ->getJson("/api/events/{$this->event->id}/changes")
            ->assertForbidden();
    }

    public function test_chat_shows_up_as_soon_as_the_invitation_is_sent(): void
    {
        $list = fn () => $this->actingAs($this->planner, 'sanctum')
            ->getJson("/api/events/{$this->event->id}/conversations")
            ->assertOk()
            ->json('conversations');

        $this->assertCount(0, $list());

        GuestMessage::logOutgoing($this->guest, '¡Hola Carmen! Te invitamos…');

        $chats = $list();
        $this->assertCount(1, $chats);
        $this->assertSame($this->guest->id, $chats[0]['guest_id']);
        $this->assertSame(0, $chats[0]['unread']);
        $this->assertFalse((bool) $chats[0]['needs_reply']);
    }
}
