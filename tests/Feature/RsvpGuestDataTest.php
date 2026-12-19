<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RsvpGuestDataTest extends TestCase
{
    use RefreshDatabase;

    private function makeGuest(array $rsvpFields, array $guestOverrides = []): Guest
    {
        $planner = User::factory()->create(['role' => 'planner']);

        $event = Event::create([
            'user_id' => $planner->id,
            'title' => 'Boda Ana & Luis',
            'couple_names' => 'Ana & Luis',
            'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(),
            'digital_invitation_addon' => true,
            'status' => 'active',
            'is_enabled' => true,
            'rsvp_fields' => $rsvpFields,
        ]);

        return Guest::create(array_merge([
            'event_id' => $event->id,
            'name' => 'Carlos Pérez',
            'phone' => '595981123456',
            'adults' => 2,
            'youth' => 0,
            'children' => 1,
            'status' => 'pending',
            'token' => 'TOK-DATA-1',
        ], $guestOverrides));
    }

    private function confirm(array $extra = [])
    {
        return $this->postJson('/api/rsvp/TOK-DATA-1', array_merge([
            'status' => 'confirmed',
            'confirmed_adults' => 2,
            'confirmed_youth' => 0,
            'confirmed_children' => 1,
        ], $extra));
    }

    public function test_page_receives_the_fields_to_ask_and_the_companions(): void
    {
        $guest = $this->makeGuest(['document' => true, 'companions' => true]);
        $guest->members()->create(['event_id' => $guest->event_id, 'name' => 'Laura', 'category' => 'adult', 'position' => 0]);

        $this->getJson('/api/rsvp/TOK-DATA-1')
            ->assertOk()
            ->assertJsonPath('event.rsvp_fields.document', true)
            ->assertJsonPath('event.rsvp_fields.companions', true)
            ->assertJsonPath('guest.members.0.name', 'Laura');
    }

    public function test_document_is_required_when_the_event_asks_for_it(): void
    {
        $guest = $this->makeGuest(['document' => true, 'companions' => false]);

        $this->confirm()->assertStatus(422);
        $this->assertSame('pending', $guest->fresh()->status);

        $this->confirm(['document_number' => '4.567.890'])->assertOk();
        $this->assertSame('4.567.890', $guest->fresh()->document_number);
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public function test_companions_are_saved_in_the_guest_list(): void
    {
        $guest = $this->makeGuest(['document' => true, 'companions' => true]);
        $existing = $guest->members()->create(['event_id' => $guest->event_id, 'name' => 'Laura', 'category' => 'adult', 'position' => 0]);

        // The adult companion needs an ID number; the child may leave it blank
        $this->confirm([
            'document_number' => '1234567',
            'members' => [
                ['id' => $existing->id, 'name' => 'Laura Gómez', 'document_number' => ''],
                ['name' => 'Tomás Pérez', 'document_number' => ''],
            ],
        ])->assertStatus(422);

        $this->confirm([
            'document_number' => '1234567',
            'members' => [
                ['id' => $existing->id, 'name' => 'Laura Gómez', 'document_number' => '7654321'],
                ['name' => 'Tomás Pérez', 'document_number' => ''],
            ],
        ])->assertOk()->assertJsonPath('guest.members.1.name', 'Tomás Pérez');

        $members = $guest->fresh()->members;
        $this->assertCount(2, $members);
        $this->assertSame($existing->id, $members[0]->id);
        $this->assertSame('7654321', $members[0]->document_number);
        $this->assertSame('adult', $members[0]->category);
        $this->assertSame('child', $members[1]->category);
        $this->assertNull($members[1]->document_number);
        $this->assertSame('Laura Gómez, Tomás Pérez', $guest->fresh()->companions);
    }

    public function test_missing_companion_name_is_rejected(): void
    {
        $this->makeGuest(['document' => false, 'companions' => true]);

        $this->confirm(['members' => [['name' => 'Laura']]])->assertStatus(422);
    }

    public function test_nothing_is_asked_when_declining_or_when_the_event_does_not_ask(): void
    {
        $guest = $this->makeGuest(['document' => true, 'companions' => true]);
        $this->postJson('/api/rsvp/TOK-DATA-1', ['status' => 'declined'])->assertOk();
        $this->assertSame('declined', $guest->fresh()->status);

        Guest::query()->delete();
        $guest = $this->makeGuest([]);
        $guest->members()->create(['event_id' => $guest->event_id, 'name' => 'Laura', 'category' => 'adult', 'position' => 0]);
        $this->confirm()->assertOk();
        $this->assertSame('confirmed', $guest->fresh()->status);
        $this->assertCount(1, $guest->fresh()->members);
    }

    public function test_admin_saves_the_option_in_event_settings(): void
    {
        $guest = $this->makeGuest([]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/event/{$guest->event_id}", ['rsvp_fields' => ['document' => true, 'companions' => false]])
            ->assertOk();

        $this->assertSame(['document' => true, 'companions' => false, 'bot_document' => false], $guest->event->fresh()->rsvp_fields);
    }

    // ─── WhatsApp bot (events without digital invitation) ───

    private function makeBotGuest(bool $askDocument, array $guestOverrides = []): Guest
    {
        config()->set('whatsapp.automation', true);
        config()->set('services.openai.api_key', null);
        $guest = $this->makeGuest(['bot_document' => $askDocument], array_merge(['adults' => 1, 'children' => 0], $guestOverrides));
        $guest->event->update(['digital_invitation_addon' => false]);

        return $guest;
    }

    private function botSays(string $message)
    {
        return $this->postJson('/api/rsvp/incoming-whatsapp', [
            'phone' => '595981123456',
            'message' => $message,
            'channel' => 'baileys',
        ])->assertOk();
    }

    public function test_bot_asks_the_document_after_confirming_and_saves_it(): void
    {
        $guest = $this->makeBotGuest(true);

        $this->botSays('1');
        $this->assertSame('awaiting_dietary', $guest->fresh()->conversation_state);

        $reply = $this->botSays('Ninguna')->json('reply');
        $this->assertStringContainsString('número de cédula', $reply);
        $this->assertStringNotContainsString('finaliza acá', $reply);
        $this->assertSame('awaiting_document', $guest->fresh()->conversation_state);

        $reply = $this->botSays('Mi cédula es 4.567.890')->json('reply');
        $this->assertStringContainsString('4567890', $reply);
        $guest->refresh();
        $this->assertSame('4567890', $guest->document_number);
        $this->assertSame('completed', $guest->conversation_state);
        $this->assertSame('confirmed', $guest->status);
    }

    public function test_bot_does_not_ask_when_the_event_has_it_off_or_the_guest_has_one(): void
    {
        $guest = $this->makeBotGuest(false);
        $this->botSays('1');
        $this->assertStringNotContainsString('cédula', $this->botSays('Ninguna')->json('reply'));
        $this->assertSame('completed', $guest->fresh()->conversation_state);

        Guest::query()->delete();
        $guest = $this->makeBotGuest(true, ['document_number' => '1234567', 'token' => 'TOK-DATA-2']);
        $this->botSays('1');
        $this->botSays('Ninguna');
        $this->assertSame('completed', $guest->fresh()->conversation_state);
    }

    public function test_bot_asks_again_then_leaves_it_to_the_planner(): void
    {
        $guest = $this->makeBotGuest(true);
        $this->botSays('1');
        $this->botSays('Ninguna');

        // A phone number is not an ID number
        $this->assertStringContainsString('No encontramos', $this->botSays('0981 123456')->json('reply'));
        $this->assertSame('awaiting_document', $guest->fresh()->conversation_state);

        $this->botSays('después te paso');
        $guest->refresh();
        $this->assertSame('completed', $guest->conversation_state);
        $this->assertNull($guest->document_number);
        $this->assertTrue((bool) $guest->needs_reply);
    }

    public function test_guest_can_still_decline_while_asked_the_document(): void
    {
        $guest = $this->makeBotGuest(true);
        $this->botSays('1');
        $this->botSays('Ninguna');

        $this->botSays('al final no vamos a poder ir');
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_document_is_read_from_common_formats(): void
    {
        $read = fn ($t) => \App\Http\Controllers\RsvpController::documentFromText($t);
        $this->assertSame('1234567', $read('1234567'));
        $this->assertSame('1234567', $read('CI: 1.234.567'));
        $this->assertSame('1234567', $read('1 234 567'));
        $this->assertSame('567890', $read('567.890'));
        $this->assertNull($read('0981 123 456'));
        $this->assertNull($read('595981123456'));
        $this->assertNull($read('somos 3'));
    }

    public function test_bot_saves_the_document_sent_at_any_moment(): void
    {
        // The invitation text asks for the ID number (confirmation happens elsewhere): guest still pending
        $guest = $this->makeBotGuest(true);

        $reply = $this->botSays('Hola! mi cédula es 4.567.890, gracias')->json('reply');
        $this->assertStringContainsString('Anotamos tu cédula *4567890*', $reply);
        $guest->refresh();
        $this->assertSame('4567890', $guest->document_number);
        $this->assertSame('pending', $guest->status);

        // A correction replaces it
        $this->botSays('1234567');
        $this->assertSame('1234567', $guest->fresh()->document_number);
    }

    public function test_bot_saves_the_document_and_keeps_the_rest_of_the_message(): void
    {
        $guest = $this->makeBotGuest(true);

        $this->botSays('Confirmo, mi CI es 3456789');
        $guest->refresh();
        $this->assertSame('3456789', $guest->document_number);
        $this->assertSame('confirmed', $guest->status);

        // Asking the menu: the cédula is thanked and the menu asked again
        $reply = $this->botSays('7654321')->json('reply');
        $this->assertStringContainsString('Anotamos tu cédula', $reply);
        $this->assertStringContainsString('restricción', $reply);
        $this->assertSame('awaiting_dietary', $guest->fresh()->conversation_state);
    }

    public function test_bot_ignores_other_numbers_and_events_without_the_option(): void
    {
        $guest = $this->makeBotGuest(true);
        $this->botSays('ya te transferí 500000 para el regalo');
        $this->assertNull($guest->fresh()->document_number);

        Guest::query()->delete();
        $guest = $this->makeBotGuest(false, ['token' => 'TOK-DATA-3']);
        $this->botSays('4567890');
        $this->assertNull($guest->fresh()->document_number);
    }
}
