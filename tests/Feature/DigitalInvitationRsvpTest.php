<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestMessage;
use App\Models\User;
use App\Services\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DigitalInvitationRsvpTest extends TestCase
{
    use RefreshDatabase;

    private function makeEventAndGuest(bool $digitalInvitation): array
    {
        $planner = User::factory()->create(['role' => 'planner']);

        $event = Event::create([
            'user_id' => $planner->id,
            'title' => 'Boda Ana & Luis',
            'couple_names' => 'Ana & Luis',
            'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(),
            'location' => 'Salón Real',
            'digital_invitation_addon' => $digitalInvitation,
            'message_template' => "¡Hola {nombre}! Te invitamos al evento de {pareja} ✨\n📍 Lugar: {lugar}\n\nRespondé directamente a este mensaje:\n1️⃣ 1 - Confirmar Asistencia\n2️⃣ 2 - No podré asistir",
            'status' => 'active',
            'is_enabled' => true,
        ]);

        $guest = Guest::create([
            'event_id' => $event->id,
            'name' => 'Carlos Pérez',
            'phone' => '595981123456',
            'passes' => 2,
            'adults' => 2,
            'youth' => 0,
            'children' => 0,
            'status' => 'pending',
            'whatsapp_status' => 'sent',
            'token' => 'TOK-DIGITAL-123',
        ]);

        return [$event, $guest];
    }

    public function test_bot_does_not_interact_when_event_has_digital_invitation(): void
    {
        config()->set('whatsapp.automation_enabled', true);
        [$event, $guest] = $this->makeEventAndGuest(true);

        $response = $this->postJson('/api/rsvp/incoming-whatsapp', [
            'phone' => '595981123456',
            'message' => '1',
            'channel' => 'baileys',
        ]);

        $response->assertOk()
            ->assertJson([
                'processed' => false,
                'reason' => 'Digital invitation event: bot disabled',
            ])
            ->assertJsonMissingPath('reply');

        $guest->refresh();
        $this->assertSame('pending', $guest->status);
        $this->assertTrue((bool) $guest->needs_reply);
        $this->assertSame(1, GuestMessage::where('guest_id', $guest->id)->where('direction', 'in')->count());
        $this->assertSame(0, GuestMessage::where('guest_id', $guest->id)->where('direction', 'out')->count());
    }

    public function test_cloud_view_invitation_button_still_delivers_web_link_without_bot_signature(): void
    {
        config()->set('whatsapp.automation_enabled', true);
        [$event, $guest] = $this->makeEventAndGuest(true);

        $response = $this->postJson('/api/rsvp/incoming-whatsapp', [
            'phone' => '595981123456',
            'message' => 'Ver invitación',
            'channel' => 'cloud',
        ]);

        $response->assertOk()
            ->assertJson(['processed' => true]);

        $reply = $response->json('reply');
        $this->assertStringContainsString('/confirmar/TOK-DIGITAL-123', $reply);
        $this->assertStringNotContainsString('1 - Confirmar', $reply);
        $this->assertStringNotContainsString('🤖', $reply);
    }

    public function test_web_rsvp_submit_clamps_passes_and_marks_conversation_completed(): void
    {
        [$event, $guest] = $this->makeEventAndGuest(true);

        $response = $this->postJson('/api/rsvp/TOK-DIGITAL-123', [
            'status' => 'confirmed',
            'confirmed_adults' => 5, // exceeds assigned 2
            'confirmed_youth' => 0,
            'confirmed_children' => 0,
            'confirmed_passes' => 5,
            'dietary_restrictions' => 'Sin gluten',
            'notes' => '¡Ahí estaremos!',
        ]);

        $response->assertOk();

        $guest->refresh();
        $this->assertSame('confirmed', $guest->status);
        $this->assertSame(2, $guest->confirmed_adults);
        $this->assertSame(2, $guest->confirmed_passes);
        $this->assertSame('completed', $guest->conversation_state);
        $this->assertNull($guest->pending_correction_from);
        $this->assertSame('Sin gluten', $guest->dietary_restrictions);
    }

    public function test_digital_invitation_messages_strip_bot_prompt_and_include_personal_link(): void
    {
        [$event, $guest] = $this->makeEventAndGuest(true);

        $invitation = WhatsAppMessage::build($guest, 'invitation', false);
        $this->assertStringContainsString('/confirmar/TOK-DIGITAL-123', $invitation);
        $this->assertStringNotContainsString('1 - Confirmar', $invitation);
        $this->assertStringNotContainsString('🤖', $invitation);

        $reminder = WhatsAppMessage::build($guest, 'reminder', false);
        $this->assertStringContainsString('/confirmar/TOK-DIGITAL-123', $reminder);
        $this->assertStringNotContainsString('Sí, voy', $reminder);
        $this->assertStringNotContainsString('🤖', $reminder);
        $this->assertLessThan(strpos($reminder, '💌 Ingresá'), strpos($reminder, '🎟️ Lugares reservados'));
    }

    public function test_attended_guest_cannot_overwrite_status_via_web_rsvp(): void
    {
        [$event, $guest] = $this->makeEventAndGuest(true);
        $guest->update(['status' => 'attended', 'confirmed_passes' => 2, 'attended_at' => now()]);

        $response = $this->postJson('/api/rsvp/TOK-DIGITAL-123', [
            'status' => 'declined',
        ]);

        $response->assertStatus(422);
        $this->assertSame('attended', $guest->fresh()->status);
    }

    public function test_resubmitting_same_confirmation_does_not_resend_whatsapp_qr(): void
    {
        config()->set('whatsapp.automation_enabled', true);
        \Illuminate\Support\Facades\Http::fake();
        [$event, $guest] = $this->makeEventAndGuest(true);
        $guest->update([
            'status' => 'confirmed',
            'confirmed_adults' => 2,
            'confirmed_passes' => 2,
        ]);

        $response = $this->postJson('/api/rsvp/TOK-DIGITAL-123', [
            'status' => 'confirmed',
            'confirmed_adults' => 2,
            'confirmed_youth' => 0,
            'confirmed_children' => 0,
            'confirmed_passes' => 2,
            'dietary_restrictions' => 'Vegetariano',
            'notes' => 'Actualizo solo la dieta',
        ]);

        $response->assertOk();
        $this->assertSame('Vegetariano', $guest->fresh()->dietary_restrictions);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_admin_can_delete_dedication_using_public_code_while_guest_cannot(): void
    {
        [$event] = $this->makeEventAndGuest(true);
        $admin = User::factory()->create(['role' => 'admin']);

        $dedication = \App\Models\EventDedication::create([
            'event_id' => $event->id,
            'author_name' => 'Foto de prueba',
            'type' => 'text',
            'message' => 'Prueba',
            'is_approved' => true,
        ]);

        // Unauthenticated visitor cannot delete
        $this->deleteJson("/api/events/{$event->public_code}/dedications/{$dedication->id}")
            ->assertStatus(401);

        // Authenticated admin can delete via public_code
        $this->actingAs($admin)
            ->deleteJson("/api/events/{$event->public_code}/dedications/{$dedication->id}")
            ->assertOk();

        $this->assertNull(\App\Models\EventDedication::find($dedication->id));
    }
}
