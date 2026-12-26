<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestActivity;
use App\Models\GuestMessage;
use App\Models\User;
use App\Services\LocationNotice;
use App\Services\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The location sent was wrong: tell the confirmed and the pending guests, each group with its own text. */
class LocationNoticeTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;
    private Event $event;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set('whatsapp.automation', true);
        config()->set('whatsapp.webhook_secret', null);
        config()->set('whatsapp.cloud.enabled', true);
        config()->set('whatsapp.cloud.phone_number_id', '123');
        config()->set('whatsapp.cloud.token', 'test-token');
        config()->set('whatsapp.cloud.business_account_id', null);
        config()->set('whatsapp.cloud.templates.invitation', 'invitacion_evento');
        config()->set('whatsapp.cloud.templates.notice', 'aviso_mensaje');
        config()->set('whatsapp.bot_url', 'http://bot.test/lead');
        config()->set('whatsapp.baileys_daily_limit', 30);
        config()->set('whatsapp.daily_limit', 100);
        config()->set('whatsapp.cloud_daily_limit', 100);
        config()->set('services.openai.api_key', null);

        $this->planner = User::factory()->create(['role' => 'planner']);
        $this->event = Event::create([
            'user_id' => $this->planner->id, 'title' => 'Boda', 'couple_names' => 'Ana & Luis', 'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(), 'location' => 'Salón Nuevo, Luque',
            'status' => 'active', 'is_enabled' => true, 'whatsapp_channel' => 'cloud',
        ]);
    }

    private function guest(string $status, array $more = []): Guest
    {
        $this->n++;
        return Guest::create($more + [
            'event_id' => $this->event->id, 'name' => "Carlos Pérez {$this->n}", 'phone' => '59598100000' . $this->n,
            'adults' => 1, 'status' => $status, 'whatsapp_status' => 'sent', 'whatsapp_channel' => 'cloud',
        ])->fresh();
    }

    private function fakeSends(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]]),
            'bot.test/*' => Http::response(['responseExSave' => ['key' => ['id' => 'ABC', 'remoteJid' => 'x']]]),
        ]);
    }

    private function runJob(Guest $guest, string $group, ?string $text = null, string $location = 'Salón Nuevo, Luque'): void
    {
        foreach (['cloud', "planner_{$this->planner->id}"] as $session) {
            Cache::forget("wa:{$session}:next_at");
        }
        (new SendWhatsAppMessageJob($guest->id, 'location', $text, ['location' => $location, 'group' => $group]))->handle();
    }

    private function send(string $group, array $guests, array $more = [])
    {
        return $this->actingAs($this->planner, 'sanctum')->postJson("/api/events/{$this->event->id}/location-notice", $more + [
            'group' => $group, 'guest_ids' => array_map(fn ($g) => $g->id, $guests), 'location' => 'Salón Nuevo, Luque',
        ]);
    }

    private function lastText(): string
    {
        $body = Http::recorded()->last()[0]->data();
        return $body['text']['body'] ?? $body['message'] ?? collect($body['template']['components'][0]['parameters'])->last()['text'];
    }

    public function test_lists_only_who_has_to_be_told_split_in_groups(): void
    {
        $yes = $this->guest('confirmed');
        $waiting = $this->guest('pending');
        $told = $this->guest('confirmed', ['location_notice' => 'Salón Nuevo, Luque']);
        $before = $this->guest('confirmed', ['location_notice' => 'Salón Viejo']);
        $this->guest('declined');
        $this->guest('attended');
        $this->guest('pending', ['whatsapp_status' => 'not_sent']);

        $json = $this->actingAs($this->planner, 'sanctum')->getJson("/api/events/{$this->event->id}/location-notice")->assertOk()->json();
        $rows = collect($json['guests'])->keyBy('id');

        $this->assertEqualsCanonicalizing([$yes->id, $waiting->id, $told->id, $before->id], $rows->keys()->all());
        $this->assertSame('confirmed', $rows[$yes->id]['group']);
        $this->assertSame('pending', $rows[$waiting->id]['group']);
        $this->assertTrue($rows[$told->id]['told']);
        $this->assertFalse($rows[$before->id]['told']);
        $this->assertStringContainsString('Tu confirmación sigue igual', $json['templates']['confirmed']);
        $this->assertStringContainsString('*1*', $json['templates']['pending']);
    }

    public function test_pending_text_follows_how_the_event_confirms(): void
    {
        $this->event->update(['digital_invitation_addon' => true]);
        $digital = LocationNotice::template($this->event->fresh(), 'pending');
        $this->assertStringContainsString('{link}', $digital);
        $this->assertStringNotContainsString('*1*', $digital);

        $this->event->update(['digital_invitation_addon' => false, 'rsvp_deadline_date' => now()->subDay()->toDateString()]);
        $this->assertStringNotContainsString('a tiempo de confirmar', LocationNotice::template($this->event->fresh(), 'pending'));

        $this->event->update(['rsvp_deadline_date' => null, 'rsvp_fields' => ['bot_document' => true, 'bot_document_only' => true]]);
        $this->assertStringNotContainsString('*1*', LocationNotice::template($this->event->fresh(), 'pending'));
    }

    public function test_queues_only_the_selected_guests_that_still_need_it(): void
    {
        Queue::fake();
        $a = $this->guest('confirmed');
        $this->guest('confirmed');
        $told = $this->guest('confirmed', ['location_notice' => 'Salón Nuevo, Luque']);
        $no = $this->guest('declined');

        $this->send('confirmed', [$a, $told, $no])->assertOk()->assertJsonPath('count', 1);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);

        $this->actingAs($this->planner, 'sanctum')->getJson("/api/events/{$this->event->id}/bulk-status")
            ->assertJson(['active' => true, 'mode' => 'location', 'total' => 1, 'sent' => 0, 'left' => 1]);
        $a->update(['location_notice' => 'Salón Nuevo, Luque', 'location_notice_sent_at' => now()]);
        $this->getJson("/api/events/{$this->event->id}/bulk-status")->assertJson(['active' => false, 'sent' => 1]);
    }

    public function test_rejects_what_must_not_go_out(): void
    {
        Queue::fake();
        $a = $this->guest('confirmed');
        $this->send('confirmed', [$a], ['text' => 'Es en {salon}'])->assertStatus(422);
        $this->send('confirmed', [$a], ['location' => 'Salón Viejo'])->assertStatus(409);
        $this->send('declined', [$a])->assertStatus(422);

        $other = User::factory()->create(['role' => 'planner']);
        $this->actingAs($other, 'sanctum')->getJson("/api/events/{$this->event->id}/location-notice")->assertForbidden();
        $hostess = User::factory()->create(['role' => 'hostess']);
        $this->actingAs($hostess, 'sanctum')->getJson("/api/events/{$this->event->id}/location-notice")->assertForbidden();

        config()->set('whatsapp.automation', false);
        $this->send('confirmed', [$a])->assertStatus(423);
        Queue::assertNothingPushed();
    }

    public function test_only_the_admin_changes_the_location_and_nothing_else_moves(): void
    {
        $this->event->update(['rsvp_fields' => ['bot_document' => true, 'bot_dietary' => false], 'message_template' => 'Hola {nombre}']);
        $this->actingAs($this->planner, 'sanctum')->putJson("/api/event/{$this->event->id}", ['location' => 'Otro']);
        $this->assertSame('Salón Nuevo, Luque', $this->event->fresh()->location);

        $before = $this->event->fresh();
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum')
            ->putJson("/api/event/{$this->event->id}", ['location' => 'Salón Final'])->assertOk();
        $after = $this->event->fresh();
        $this->assertSame('Salón Final', $after->location);
        $this->assertSame($before->rsvp_fields, $after->rsvp_fields);
        $this->assertSame($before->message_template, $after->message_template);
    }

    public function test_confirmed_guest_gets_it_once_inside_the_official_template(): void
    {
        $this->fakeSends();
        $guest = $this->guest('confirmed', ['conversation_state' => 'completed']);
        $this->runJob($guest, 'confirmed');
        $this->runJob($guest, 'confirmed');

        Http::assertSentCount(1);
        $text = $this->lastText();
        $this->assertStringStartsWith('Te pedimos disculpas', preg_replace('/^🙏\s*/u', '', $text));
        $this->assertStringContainsString('Salón Nuevo, Luque', $text);
        $this->assertStringContainsString('maps.google.com', $text);

        $guest->refresh();
        $this->assertSame('Salón Nuevo, Luque', $guest->location_notice);
        $this->assertNotNull($guest->location_notice_sent_at);
        $this->assertSame('completed', $guest->conversation_state);
        $this->assertSame(0, (int) $guest->reminder_count);
        $this->assertSame(1, GuestMessage::where('guest_id', $guest->id)->where('direction', 'out')->count());
        $this->assertSame(1, GuestActivity::where('guest_id', $guest->id)->where('action', 'location_sent')->count());

        // Changed again: they can be told again
        $this->event->update(['location' => 'Salón Final']);
        $this->runJob($guest, 'confirmed', null, 'Salón Final');
        Http::assertSentCount(2);
        $this->assertStringContainsString('Salón Final', $this->lastText());
    }

    public function test_edited_text_goes_only_to_its_group(): void
    {
        $this->fakeSends();
        $guest = $this->guest('pending');
        $this->runJob($guest, 'pending', 'Ojo {nombre}: es en {lugar}');
        $this->assertStringStartsWith("Ojo {$guest->name}: es en Salón Nuevo, Luque", $this->lastText());

        // Confirmed while the pending text was waiting in the queue
        $answered = $this->guest('confirmed');
        $this->runJob($answered, 'pending', 'Ojo {nombre}: confirmá');
        $this->assertStringContainsString('Tu confirmación sigue igual', $this->lastText());
    }

    public function test_nothing_goes_out_if_declined_or_the_location_changed_meanwhile(): void
    {
        $this->fakeSends();
        $this->runJob($this->guest('declined'), 'pending');
        $this->runJob($this->guest('confirmed'), 'confirmed', 'Es en Salón Viejo', 'Salón Viejo');
        Http::assertNothingSent();
    }

    public function test_pending_guest_can_answer_the_notice(): void
    {
        $this->fakeSends();
        $guest = $this->guest('pending', ['conversation_state' => 'completed']);
        Cache::put("chat_closed:{$guest->id}", true, 600);
        $this->runJob($guest, 'pending');
        $this->assertFalse(Cache::has("chat_closed:{$guest->id}"));

        $this->postJson('/api/rsvp/incoming-whatsapp', ['phone' => $guest->phone, 'message' => '1', 'channel' => 'baileys'])->assertOk();
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public function test_bot_quota_applies_to_pending_but_not_to_confirmed_guests(): void
    {
        $this->fakeSends();
        $this->event->update(['whatsapp_channel' => 'baileys']);
        config()->set('whatsapp.baileys_daily_limit', 1);
        WhatsAppGateway::countBaileysColdSend();

        $this->runJob($this->guest('pending', ['whatsapp_channel' => 'baileys']), 'pending');
        Http::assertNothingSent();

        $this->runJob($this->guest('confirmed', ['whatsapp_channel' => 'baileys']), 'confirmed');
        Http::assertSentCount(1);
        $this->assertStringStartsWith('¡Hola Carlos', $this->lastText());
    }

    public function test_goes_through_the_official_number_when_the_bot_is_down(): void
    {
        $this->fakeSends();
        $this->event->update(['whatsapp_channel' => 'auto']);
        WhatsAppGateway::markBotDown('bad-request');
        $guest = $this->guest('confirmed', ['whatsapp_channel' => 'baileys']);
        $this->runJob($guest, 'confirmed');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com'));
        $this->assertSame('cloud', $guest->fresh()->whatsapp_channel);
    }
}
