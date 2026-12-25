<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventTeamMessage;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamChannelTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;
    private User $hostess;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planner = User::factory()->create(['role' => 'planner', 'name' => 'Laura']);
        $this->hostess = User::factory()->create(['role' => 'hostess', 'name' => 'Camila', 'planner_id' => $this->planner->id]);
        $this->event = $this->makeEvent($this->planner);
        $this->event->hostesses()->attach($this->hostess->id);
    }

    private function makeEvent(User $planner, array $data = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $planner->id, 'title' => 'Boda Ana & Luis', 'couple_names' => 'Ana & Luis',
            'event_date' => now()->toDateString(), 'location' => 'Salón Veranda', 'status' => 'active', 'is_enabled' => true,
        ], $data));
    }

    private function as(User $user): self
    {
        return $this->actingAs($user, 'sanctum');
    }

    private function changes(User $user): array
    {
        return $this->as($user)->getJson("/api/events/{$this->event->id}/changes")->assertOk()->json();
    }

    public function test_door_and_planner_talk_and_unread_is_per_person(): void
    {
        $url = "/api/events/{$this->event->id}/team-messages";
        $this->as($this->hostess)->getJson($url)->assertOk()->assertExactJson(['messages' => []]);
        $before = $this->changes($this->planner);
        $this->assertSame(0, $before['team_unread']);

        $sent = $this->as($this->hostess)->postJson($url, ['body' => 'Falta una silla en la mesa 4', 'kind' => 'alert', 'tag' => 'table_issue'])
            ->assertCreated()
            ->assertJsonPath('message.kind', 'alert')
            ->assertJsonPath('message.tag', 'table_issue')
            ->assertJsonPath('message.event_id', $this->event->id)
            ->assertJsonPath('message.user', ['id' => $this->hostess->id, 'name' => 'Camila', 'role' => 'hostess'])
            ->json('message');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $sent['created_at']);
        $this->assertEqualsWithDelta(now()->timestamp, strtotime($sent['created_at']), 5);

        // Her own message isn't unread for her; it is for the planner, until the planner opens the channel
        $this->assertSame(0, $this->changes($this->hostess)['team_unread']);
        $after = $this->changes($this->planner);
        $this->assertSame(1, $after['team_unread']);
        $this->assertSame((string) $sent['id'], $after['team_messages']);
        $this->assertNotSame($before['team_messages'], $after['team_messages']);
        $this->assertSame($before['messages'], $after['messages']);

        $this->as($this->planner)->postJson($url, ['body' => 'Voy'])->assertCreated()->assertJsonPath('message.kind', 'text');
        $list = $this->as($this->planner)->getJson($url)->assertOk()->json('messages');
        $this->assertSame(['Falta una silla en la mesa 4', 'Voy'], array_column($list, 'body'));
        $this->assertSame(0, $this->changes($this->planner)['team_unread']);
        $this->assertSame(1, $this->changes($this->hostess)['team_unread']);

        // An older read arriving late doesn't bring messages back as unread
        EventTeamMessage::markRead($this->event->id, $this->planner->id, 1);
        $this->assertSame(0, $this->changes($this->planner)['team_unread']);
    }

    public function test_hostess_gets_nothing_about_the_guests_conversations(): void
    {
        Guest::create(['event_id' => $this->event->id, 'name' => 'Eva', 'phone' => '595981000111', 'unread_messages' => 3]);

        $this->assertSame(['messages' => null, 'unread' => 0, 'team_messages' => '0', 'team_unread' => 0], $this->changes($this->hostess));
        $this->assertSame(3, $this->changes($this->planner)['unread']);
        $this->as($this->hostess)->getJson("/api/events/{$this->event->id}/conversations")->assertForbidden();
    }

    public function test_only_people_of_the_event_can_use_the_channel(): void
    {
        $url = "/api/events/{$this->event->id}/team-messages";
        $this->getJson($url)->assertUnauthorized();
        foreach ([User::factory()->create(['role' => 'planner']), User::factory()->create(['role' => 'hostess'])] as $stranger) {
            $this->as($stranger)->getJson($url)->assertForbidden();
            $this->as($stranger)->postJson($url, ['body' => 'hola'])->assertForbidden();
            $this->as($stranger)->getJson("/api/events/{$this->event->id}/changes")->assertForbidden();
        }
        $this->as(User::factory()->create(['role' => 'admin']))->getJson($url)->assertOk();
        $this->assertSame(0, EventTeamMessage::count());
    }

    public function test_invalid_messages_are_rejected(): void
    {
        $post = fn (array $data) => $this->as($this->hostess)->postJson("/api/events/{$this->event->id}/team-messages", $data);
        $post(['body' => '   '])->assertUnprocessable();
        $post(['body' => str_repeat('a', 1001)])->assertUnprocessable();
        $post(['body' => 'x', 'kind' => 'system'])->assertUnprocessable();
        $post(['body' => 'x', 'tag' => 'otro'])->assertUnprocessable();
        $post(['body' => 'x', 'kind' => 'text', 'tag' => null])->assertCreated();
    }

    public function test_radar_has_the_same_numbers_as_the_guest_list(): void
    {
        $guest = fn (array $data) => Guest::create($data + ['event_id' => $this->event->id, 'phone' => '595981' . random_int(100000, 999999)]);
        $guest(['name' => 'Pendiente', 'adults' => 2]);
        $guest(['name' => 'No va', 'adults' => 2, 'status' => 'declined']);
        $guest(['name' => 'A mano', 'adults' => 3, 'status' => 'confirmed']);
        $guest(['name' => 'Parcial', 'adults' => 4])->update(['status' => 'confirmed', 'confirmed_adults' => 2]);
        $guest(['name' => 'Adentro', 'adults' => 2, 'youth' => 1])->update(['status' => 'attended', 'attended_at' => now()->subHour()]);
        $family = $guest(['name' => 'Llegó en partes', 'adults' => 4, 'status' => 'confirmed']);
        $family->update(['status' => 'attended', 'attended_people' => 1, 'attended_at' => now()->subMinutes(30)]);
        $family->members()->create(['event_id' => $this->event->id, 'name' => 'Leo', 'attended_at' => $late = now()->subMinutes(5)]);
        $this->as($this->hostess)->postJson("/api/events/{$this->event->id}/team-messages", ['body' => 'Llegó el cortejo', 'kind' => 'alert', 'tag' => 'vip_arrived']);

        $empty = $this->makeEvent($this->planner, ['title' => 'Vacío', 'event_date' => now()->subMonth()->toDateString()]);
        $foreign = $this->makeEvent(User::factory()->create(['role' => 'planner']));

        $events = collect($this->as($this->planner)->getJson('/api/events/live-summary')->assertOk()->json('events'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$this->event->id, $empty->id], $events->keys()->all());

        $row = $events[$this->event->id];
        $stats = $this->as($this->planner)->getJson("/api/events/{$this->event->id}/guests")->assertOk()->json('stats');
        $this->assertSame(
            [$stats['confirmed_guests'], $stats['attended_guests'], $stats['confirmed_passes'], $stats['attended_passes']],
            [$row['confirmed_count'], $row['attended_count'], $row['confirmed_passes'], $row['attended_passes']],
        );
        $this->assertSame([4, 2, 12, 4], [$row['confirmed_count'], $row['attended_count'], $row['confirmed_passes'], $row['attended_passes']]);
        $this->assertSame($late->toIso8601ZuluString(), $row['last_checkin_at']);
        $this->assertTrue($row['is_active']);
        $this->assertSame(1, $row['team_unread']);
        $this->assertSame('Llegó el cortejo', $row['last_team_message']['body']);
        $this->assertSame('Camila', $row['last_team_message']['user_name']);

        $this->assertFalse($events[$empty->id]['is_active']);
        $this->assertSame([0, 0, null, null], [$events[$empty->id]['confirmed_passes'], $events[$empty->id]['team_unread'], $events[$empty->id]['last_checkin_at'], $events[$empty->id]['last_team_message']]);

        $this->as(User::factory()->create(['role' => 'admin']))->getJson('/api/events/live-summary')->assertOk()->assertJsonCount(3, 'events');
        $this->as($this->hostess)->getJson('/api/events/live-summary')->assertForbidden();
        $this->assertNotNull($foreign);
    }
}
