<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Bulk sends: the bot's long pauses must not hold back what goes out through the official number. */
class SendScheduleTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeSecond();
        foreach ([
            'automation' => true, 'cloud.enabled' => true, 'cloud.phone_number_id' => '123', 'cloud.token' => 't',
            'cloud.business_account_id' => null, 'cloud.templates.invitation' => 'invitacion_evento',
            'min_delay' => 100, 'max_delay' => 100, 'cloud_min_delay' => 3, 'cloud_max_delay' => 3,
            'baileys_daily_limit' => 2, 'cloud_daily_limit' => 250,
        ] as $key => $value) {
            config()->set("whatsapp.{$key}", $value);
        }
    }

    private function guests(string $channel, int $count, array $more = []): array
    {
        $this->event = Event::create([
            'user_id' => User::factory()->create(['role' => 'planner'])->id, 'title' => 'Boda', 'couple_names' => 'Ana & Luis',
            'event_type' => 'boda', 'event_date' => now()->addMonth()->toDateString(), 'location' => 'Salón',
            'status' => 'active', 'is_enabled' => true, 'whatsapp_channel' => $channel,
        ]);
        $this->actingAs($this->event->planner, 'sanctum');
        return array_map(fn ($i) => Guest::create($more + [
            'event_id' => $this->event->id, 'name' => "Invitado {$i}", 'phone' => '59598100000' . $i, 'adults' => 1,
            'status' => 'pending', 'whatsapp_status' => 'sent',
        ])->id, range(1, $count));
    }

    private function delays(): array
    {
        return Queue::pushed(SendWhatsAppMessageJob::class)->map(fn ($j) => (int) round(now()->diffInSeconds($j->delay)))->sort()->values()->all();
    }

    public function test_official_number_sends_seconds_apart(): void
    {
        $ids = $this->guests('cloud', 5);
        $this->postJson("/api/events/{$this->event->id}/send-bulk-queue", ['mode' => 'reminder', 'guest_ids' => $ids])
            ->assertOk()->assertJsonPath('estimated_minutes', 1);
        $this->assertSame([0, 3, 6, 9, 12], $this->delays());
    }

    public function test_bot_keeps_its_pauses(): void
    {
        config()->set('whatsapp.baileys_daily_limit', 30);
        $ids = $this->guests('baileys', 3);
        $this->postJson("/api/events/{$this->event->id}/send-bulk-queue", ['mode' => 'reminder', 'guest_ids' => $ids])->assertOk();
        $this->assertSame([0, 100, 200], $this->delays());
    }

    public function test_auto_event_uses_a_line_for_each_number(): void
    {
        $ids = $this->guests('auto', 5, ['whatsapp_status' => 'not_sent']);
        $this->postJson("/api/events/{$this->event->id}/send-bulk-queue", ['mode' => 'invitation', 'guest_ids' => $ids])->assertOk();
        // 2 through the bot (0, 100) and the other 3 through the official number (0, 3, 6)
        $this->assertSame([0, 0, 3, 6, 100], $this->delays());
    }

    public function test_corrections_and_location_too(): void
    {
        $ids = $this->guests('cloud', 3, ['status' => 'confirmed', 'whatsapp_channel' => 'cloud']);
        $this->postJson("/api/events/{$this->event->id}/send-count-correction", ['guest_ids' => $ids])->assertOk();
        $this->assertSame([0, 3, 6], $this->delays());
        Queue::fake();
        $this->postJson("/api/events/{$this->event->id}/location-notice", ['group' => 'confirmed', 'guest_ids' => $ids, 'location' => 'Salón'])->assertOk();
        $this->assertSame([0, 3, 6], $this->delays());
        Queue::fake();
        Guest::whereIn('id', $ids)->update(['pending_correction_from' => 2]);
        $this->postJson("/api/events/{$this->event->id}/send-corrections", ['guest_ids' => $ids])->assertOk();
        $this->assertSame([0, 3, 6], $this->delays());
    }

    public function test_automatic_reminders_too(): void
    {
        $this->guests('cloud', 3, ['last_sent_at' => now()->subDays(5)]);
        $this->event->update(['reminder_interval_days' => 2, 'reminder_max_count' => 3]);
        $this->artisan('rsvp:process-deadlines')->assertSuccessful();
        $this->assertSame([0, 3, 6], $this->delays());
    }
}
