<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use App\Services\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudFallbackTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('whatsapp.automation', true);
        config()->set('whatsapp.cloud.enabled', true);
        config()->set('whatsapp.cloud.phone_number_id', '123');
        config()->set('whatsapp.cloud.token', 'test-token');
        config()->set('whatsapp.cloud.templates.invitation', 'invitacion_evento');
        config()->set('whatsapp.bot_url', 'http://bot.test/lead');
        // Not the values of the local .env
        config()->set('whatsapp.cloud.business_account_id', null);
        config()->set('whatsapp.baileys_daily_limit', 30);
    }

    private function makeGuest(string $mode, array $guestOverrides = []): Guest
    {
        $this->planner = User::factory()->create(['role' => 'planner']);
        $event = Event::create([
            'user_id' => $this->planner->id,
            'title' => 'Boda Ana & Luis',
            'couple_names' => 'Ana & Luis',
            'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
            'is_enabled' => true,
            'whatsapp_channel' => $mode,
        ]);

        return Guest::create(array_merge([
            'event_id' => $event->id,
            'name' => 'Carlos Pérez',
            'phone' => '595981123456',
            'adults' => 1,
            'status' => 'pending',
            'token' => 'TOK-FALLBACK-1',
        ], $guestOverrides));
    }

    private function fakeMetaTemplateMissing(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => [
                'code' => 132001,
                'message' => 'Template name does not exist in the translation',
                'error_data' => ['details' => 'template name (invitacion_evento) does not exist in es'],
            ]], 404),
            'bot.test/*' => Http::response(['responseExSave' => ['key' => ['id' => 'ABC', 'remoteJid' => 'x']]], 200),
        ]);
    }

    public function test_setup_errors_are_told_apart_from_guest_errors(): void
    {
        $this->assertTrue(WhatsAppGateway::cloudSetupError(['ok' => false, 'code' => 132001, 'error' => '132001: no existe']));
        $this->assertTrue(WhatsAppGateway::cloudSetupError(['ok' => false, 'error' => 'Plantilla de WhatsApp no configurada']));
        // Number not on WhatsApp / rate limit: not a setup problem
        $this->assertFalse(WhatsAppGateway::cloudSetupError(['ok' => false, 'code' => 131026, 'error' => 'undeliverable']));
        $this->assertFalse(WhatsAppGateway::cloudSetupError(['ok' => false, 'code' => 130429, 'error' => 'rate']));
        $this->assertFalse(WhatsAppGateway::cloudSetupError(['ok' => true]));
    }

    public function test_auto_event_uses_the_bot_while_the_official_api_is_down(): void
    {
        $guest = $this->makeGuest('auto', ['whatsapp_channel' => 'cloud']);
        $this->assertSame('cloud', WhatsAppGateway::channelForInvitation($guest));

        WhatsAppGateway::markCloudInvitationsDown('132001: template does not exist');

        $this->assertFalse(WhatsAppGateway::cloudInvitationsAvailable());
        $this->assertSame('132001: template does not exist', WhatsAppGateway::cloudInvitationsError());
        $this->assertSame('baileys', WhatsAppGateway::channelForInvitation($guest->fresh()));
    }

    public function test_official_only_event_never_switches_to_the_bot(): void
    {
        $guest = $this->makeGuest('cloud');
        WhatsAppGateway::markCloudInvitationsDown('132001: template does not exist');

        $this->assertSame('cloud', WhatsAppGateway::channelForInvitation($guest));
    }

    public function test_send_now_goes_through_the_bot_when_the_official_template_is_missing(): void
    {
        $guest = $this->makeGuest('auto', ['whatsapp_channel' => 'cloud']);
        $this->fakeMetaTemplateMissing();

        $this->actingAs($this->planner, 'sanctum')
            ->postJson("/api/guests/{$guest->id}/send-auto")
            ->assertOk();

        $guest->refresh();
        $this->assertSame('sent', $guest->whatsapp_status);
        $this->assertSame('baileys', $guest->whatsapp_channel);
        $this->assertFalse(WhatsAppGateway::cloudInvitationsAvailable());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'bot.test'));
    }

    private function fakeBotRejects($meta = null): void
    {
        config()->set('whatsapp.baileys_daily_limit', 2);
        Http::fake([
            'graph.facebook.com/*' => $meta ?? Http::response(['messages' => [['id' => 'wamid.1']]], 200),
            'bot.test/*' => Http::response(['error' => 'No se pudo enviar el mensaje', 'detail' => 'bad-request'], 500),
        ]);
    }

    private function sentTo(string $host): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), $host) && $request->method() === 'POST')->count();
    }

    public function test_send_now_goes_through_the_official_api_when_the_bot_fails(): void
    {
        // Also a guest who already talked to the bot
        $guest = $this->makeGuest('auto', ['whatsapp_channel' => 'baileys']);
        $this->fakeBotRejects();

        $this->actingAs($this->planner, 'sanctum')->postJson("/api/guests/{$guest->id}/send-auto")->assertOk();

        $this->assertSame('sent', $guest->fresh()->whatsapp_status);
        $this->assertSame('cloud', $guest->fresh()->whatsapp_channel);
        $this->assertSame(1, $this->sentTo('bot.test'));
        $this->assertSame(1, $this->sentTo('graph.facebook.com'));

        // The next ones don't try the bot first; half an hour later it is tried again
        $other = Guest::create(['event_id' => $guest->event_id, 'name' => 'Eva', 'phone' => '595981000111', 'adults' => 1, 'status' => 'pending', 'token' => 'TOK-2']);
        $this->assertSame('cloud', WhatsAppGateway::channelForInvitation($other));
        $this->travel(31)->minutes();
        $this->assertSame('baileys', WhatsAppGateway::channelForInvitation($other));
    }

    public function test_bot_only_event_never_switches_to_the_official_api(): void
    {
        $guest = $this->makeGuest('baileys');
        $this->fakeBotRejects();

        $this->actingAs($this->planner, 'sanctum')->postJson("/api/guests/{$guest->id}/send-auto")->assertStatus(500);

        $this->assertSame(0, $this->sentTo('graph.facebook.com'));
        $this->assertNotSame('sent', $guest->fresh()->whatsapp_status);
    }

    public function test_both_numbers_failing_ends_with_an_error_and_no_loop(): void
    {
        $guest = $this->makeGuest('auto');
        $this->fakeBotRejects(Http::response(['error' => ['code' => 190, 'message' => 'token']], 401));

        $this->actingAs($this->planner, 'sanctum')->postJson("/api/guests/{$guest->id}/send-auto")->assertStatus(500);

        $this->assertSame(1, $this->sentTo('bot.test'));
        $this->assertNotSame('sent', $guest->fresh()->whatsapp_status);
    }

    public function test_a_bot_timeout_is_not_sent_again_through_the_official_api(): void
    {
        $guest = $this->makeGuest('auto');
        $result = ['ok' => false, 'retry' => false, 'uncertain' => true, 'error' => 'cURL error 28'];

        $this->assertFalse(WhatsAppGateway::officialCanReplaceBot($guest, $result));
    }

    public function test_bulk_send_goes_through_the_official_api_when_the_bot_fails(): void
    {
        $guest = $this->makeGuest('auto', ['whatsapp_channel' => 'baileys']);
        $this->fakeBotRejects();

        // First try: the bot fails and the message goes back to the queue. Second one: official API
        $job = (new \App\Jobs\SendWhatsAppMessageJob($guest->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertReleased();
        $this->assertNotSame('sent', $guest->fresh()->whatsapp_status);

        (new \App\Jobs\SendWhatsAppMessageJob($guest->id))->withFakeQueueInteractions()->handle();
        $this->assertSame('sent', $guest->fresh()->whatsapp_status);
        $this->assertSame('cloud', $guest->fresh()->whatsapp_channel);
        $this->assertSame(1, $this->sentTo('bot.test'));
    }

    public function test_send_now_explains_when_the_bot_has_no_quota_left_either(): void
    {
        $guest = $this->makeGuest('auto', ['whatsapp_channel' => 'cloud']);
        $this->fakeMetaTemplateMissing();
        config()->set('whatsapp.baileys_daily_limit', 0);

        $response = $this->actingAs($this->planner, 'sanctum')
            ->postJson("/api/guests/{$guest->id}/send-auto")
            ->assertStatus(429);

        $this->assertStringContainsString('El WhatsApp oficial no puede enviar invitaciones', $response->json('message'));
        $this->assertNotSame('sent', $guest->fresh()->whatsapp_status);
    }
}
