<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Percentage of the background sends, with the queue in the database like on the server. */
class SendProgressTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['automation' => true, 'cloud.enabled' => true, 'cloud.phone_number_id' => '1', 'cloud.token' => 't', 'cloud.business_account_id' => null,
            'cloud.templates.invitation' => 'invitacion_evento', 'baileys_daily_limit' => 0, 'cloud_daily_limit' => 250] as $key => $value) {
            config()->set("whatsapp.{$key}", $value);
        }
        config()->set('queue.default', 'database');
        $planner = User::factory()->create(['role' => 'planner']);
        $this->event = Event::create([
            'user_id' => $planner->id, 'title' => 'Boda', 'couple_names' => 'Ana & Luis', 'event_type' => 'boda', 'location' => 'Salón Nuevo',
            'event_date' => now()->addMonth()->toDateString(), 'status' => 'active', 'is_enabled' => true, 'whatsapp_channel' => 'cloud',
        ]);
        $this->actingAs($planner, 'sanctum');
    }

    private function guest(array $more = []): Guest
    {
        static $n = 0;
        return Guest::create($more + ['event_id' => $this->event->id, 'name' => 'G' . ++$n, 'phone' => '59598' . (1000000 + $n), 'adults' => 1,
            'status' => 'pending', 'whatsapp_status' => 'not_sent'])->fresh();
    }

    private function queue(array $data): void
    {
        $this->postJson("/api/events/{$this->event->id}/send-bulk-queue", $data)->assertOk();
    }

    private function sends(): array
    {
        return collect($this->getJson("/api/events/{$this->event->id}/bulk-status")->assertOk()->json('sends'))->keyBy('mode')->all();
    }

    // The job of this guest finished (sent or not)
    private function leaveQueue(Guest $guest): void
    {
        DB::table('jobs')->get()->filter(fn ($j) => str_contains(json_decode($j->payload, true)['data']['command'], "guestId\";i:{$guest->id};"))
            ->each(fn ($j) => DB::table('jobs')->where('id', $j->id)->delete());
    }

    public function test_percentage_goes_on_for_hours_and_ends_at_100(): void
    {
        [$a, $b, $c] = [$this->guest(), $this->guest(), $this->guest()];
        $this->queue(['mode' => 'invitation']);
        $this->assertSame([0, 3], [$this->sends()['invitation']['percent'], $this->sends()['invitation']['left']]);

        $a->update(['whatsapp_status' => 'sent', 'last_sent_at' => now()]);
        $this->leaveQueue($a);
        $this->travel(5)->hours();
        $send = $this->sends()['invitation'];
        $this->assertSame([33, 1, 2, true], [$send['percent'], $send['sent'], $send['left'], $send['active']]);

        GuestActivity::record($b, 'invitation_failed', 'rechazado');
        $this->leaveQueue($b);
        $this->leaveQueue($c); // lost: it isn't waited for forever
        $send = $this->sends()['invitation'];
        $this->assertSame([100, 1, 1, 1, true], [$send['percent'], $send['sent'], $send['failed'], $send['skipped'], $send['finished']]);
        $this->travel(11)->minutes();
        $this->assertSame([], $this->sends());
    }

    public function test_each_kind_has_its_own_percentage(): void
    {
        $new = $this->guest();
        // Had a reminder before: being queued again doesn't count as sent
        $waiting = $this->guest(['whatsapp_status' => 'sent']);
        $waiting->forceFill(['reminder_count' => 1, 'reminder_sent_at' => now()->subDays(2)])->save();
        $yes = $this->guest(['whatsapp_status' => 'sent', 'status' => 'confirmed']);

        $this->queue(['mode' => 'invitation', 'guest_ids' => [$new->id]]);
        $this->queue(['mode' => 'reminder', 'guest_ids' => [$waiting->id]]);
        $this->postJson("/api/events/{$this->event->id}/location-notice", ['group' => 'confirmed', 'guest_ids' => [$yes->id], 'location' => 'Salón Nuevo'])->assertOk();
        $this->travel(3)->minutes();
        $sends = $this->sends();
        $this->assertEqualsCanonicalizing(['invitation', 'reminder', 'location'], array_keys($sends));
        $this->assertSame([0, 0, 0], array_column($sends, 'percent'));

        $waiting->refresh()->update(['reminder_count' => 2]);
        $this->leaveQueue($waiting);
        $sends = $this->sends();
        $this->assertSame([100, 0, 0], [$sends['reminder']['percent'], $sends['invitation']['percent'], $sends['location']['percent']]);
    }

    public function test_what_was_stopped_stays_stopped_after_a_new_send(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'w']]])]);
        [$a, $b] = [$this->guest(), $this->guest()];
        $old = new SendWhatsAppMessageJob($a->id, 'invitation');
        $this->queue(['mode' => 'invitation', 'guest_ids' => [$a->id]]);
        $this->travel(5)->seconds();
        $this->postJson("/api/events/{$this->event->id}/cancel-bulk-queue")->assertOk();
        $this->assertSame([], $this->sends());

        // Same second as the stop
        $this->queue(['mode' => 'invitation', 'guest_ids' => [$b->id]]);
        $old->handle();
        $this->assertSame('not_sent', $a->fresh()->whatsapp_status);
        (new SendWhatsAppMessageJob($b->id, 'invitation'))->handle();
        $this->assertSame('sent', $b->fresh()->whatsapp_status);
    }
}
