<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\GuestMessage;
use App\Models\User;
use App\Services\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Real conversation that went wrong (24/12): the bot repeated itself to questions and to "ok, si voy", and
 * stopped listening when a person of the organization wrote in the chat.
 */
class WhatsAppConversationTest extends TestCase
{
    use RefreshDatabase;

    private function makeGuest(array $overrides = []): Guest
    {
        Http::preventStrayRequests();
        config()->set('whatsapp.automation', true);
        config()->set('whatsapp.webhook_secret', null);
        config()->set('services.openai.api_key', null);

        $event = Event::create([
            'user_id' => User::factory()->create(['role' => 'planner'])->id,
            'title' => 'Quince de Rihana',
            'couple_names' => 'Rihana Ruiz',
            'event_type' => 'quince',
            'event_date' => now()->addMonth()->toDateString(),
            'rsvp_deadline_date' => now()->addDays(5)->toDateString(),
            'status' => 'active',
            'is_enabled' => true,
            'rsvp_fields' => ['bot_document' => true],
        ]);

        return Guest::create(array_merge([
            'event_id' => $event->id,
            'name' => 'Benjamin Otazu',
            'phone' => '595981123456',
            'adults' => 1,
            'youth' => 0,
            'children' => 0,
            'status' => 'pending',
            'token' => 'TOK-CHAT-1',
        ], $overrides));
    }

    private function says(string $message): ?string
    {
        return $this->postJson('/api/rsvp/incoming-whatsapp', [
            'phone' => '595981123456', 'message' => $message, 'channel' => 'baileys',
        ])->assertOk()->json('reply');
    }

    private function plannerWrites(Guest $guest, string $body = 'Aguardamos tu cédula'): void
    {
        GuestMessage::create(['event_id' => $guest->event_id, 'guest_id' => $guest->id, 'direction' => 'out', 'author' => 'planner', 'body' => $body]);
    }

    public function test_the_whole_conversation_without_ai(): void
    {
        $guest = $this->makeGuest();

        $reply = $this->says('hasta cuando hay tiempo de responder');
        $this->assertStringContainsString(now()->addDays(5)->locale('es')->isoFormat('D [de] MMMM'), $reply);
        $this->assertSame('pending', $guest->fresh()->status);

        $reply = $this->says('yo tengo un valido para darle a alguien?');
        $this->assertStringContainsString('*1 persona*', $reply);
        $this->assertTrue((bool) $guest->fresh()->needs_reply);

        $this->assertStringContainsString('pase de ingreso', $this->says('ok, si voy'));
        $this->assertSame('confirmed', $guest->fresh()->status);

        $this->assertStringContainsString('número de cédula', $this->says('ninguna'));

        $reply = $this->says('yo ya confirme');
        $this->assertStringContainsString('ya está confirmada', $reply);
        $this->assertStringContainsString('número de cédula', $reply);

        $this->says('1234567');
        $this->assertSame('1234567', $guest->fresh()->document_number);
        $this->assertSame('completed', $guest->fresh()->conversation_state);
    }

    public static function yesMessages(): array
    {
        return array_map(fn ($m) => [$m], ['ok, si voy', 'Dale, voy!', 'hola! sí, ahí estaremos', 'ok si', 'Claro que sí, cuenten conmigo 🎉', 'si, voy a poder ir']);
    }

    #[DataProvider('yesMessages')]
    public function test_plain_yes_confirms(string $message): void
    {
        $guest = $this->makeGuest();
        $this->says($message);
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public static function notYesMessages(): array
    {
        return array_map(fn ($m) => [$m], ['ok, si puedo voy', 'dale, si voy les aviso', 'ok gracias', 'dale', 'hola, si voy puedo llevar a mi novia?', 'ok, vamos a ver', 'ok, creo que si']);
    }

    #[DataProvider('notYesMessages')]
    public function test_anything_else_does_not_confirm(string $message): void
    {
        $guest = $this->makeGuest();
        $this->says($message);
        $this->assertSame('pending', $guest->fresh()->status);
    }

    public function test_ok_but_not_going_is_a_decline(): void
    {
        $guest = $this->makeGuest();
        $this->says('ok, no voy');
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_bot_stays_active_after_a_person_writes(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, 'Hola Benjamin, soy Cyn de la organización');

        $this->assertStringContainsString('Podés responder hasta', $this->says('hasta cuando puedo responder?'));
        $this->assertStringContainsString('pase de ingreso', $this->says('ok, si voy'));
        $this->assertSame('confirmed', $guest->fresh()->status);

        $this->plannerWrites($guest, 'Genial!');
        $this->assertStringContainsString('número de cédula', $this->says('soy celiaco'));
        $this->assertSame('soy celiaco', $guest->fresh()->dietary_restrictions);

        $this->plannerWrites($guest, 'Aguardamos tu número de cédula para completar la confirmación');
        $this->assertStringContainsString('ya está confirmada', $this->says('yo ya confirme'));

        $reply = $this->says('1.234.567');
        $this->assertStringContainsString('1234567', $reply);
        $this->assertStringNotContainsString('finaliza acá', $reply);
        $this->assertSame('1234567', $guest->fresh()->document_number);

        // Changes their mind with a person in the chat
        $this->plannerWrites($guest, 'Gracias, te esperamos');
        $this->assertNotNull($this->says('al final no voy a poder ir'));
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_answers_to_a_person_are_not_taken_by_the_bot(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, 'tenemos agendado este número como benjamin otazu, ¿es correcto?');
        $this->assertNull($this->says('si'));
        $this->assertSame('pending', $guest->fresh()->status);
        $this->assertTrue((bool) $guest->fresh()->needs_reply);

        $this->assertNull($this->says('hola q tal, yo no soy belen ezquer'));
        $this->assertNull($this->says('no puedo ahora, despues te paso'));
        $this->assertSame('pending', $guest->fresh()->status);

        // The person asks what the bot needs to know
        $this->plannerWrites($guest, '¿Vas a venir a la fiesta?');
        $this->assertNotNull($this->says('si'));
        $this->assertSame('confirmed', $guest->fresh()->status);

        // Asking the menu: talking to the person is not a menu
        $this->plannerWrites($guest, '¿Este es tu número?');
        $this->assertNull($this->says('si, es mi numero'));
        $this->assertNull($guest->fresh()->dietary_restrictions);
        $this->assertSame('awaiting_dietary', $guest->fresh()->conversation_state);
    }

    public function test_bot_speaks_normally_once_it_was_the_last_to_write(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, '¿es correcto tu número?');
        $this->travel(3)->hours();
        GuestMessage::logOutgoing($guest, 'Recordatorio: respondé 1 o 2');
        $this->says('si');
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    private function aiDecides(array $decision): void
    {
        config()->set('services.openai.api_key', 'test');
        config()->set('whatsapp.ai_enabled', true);
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode($decision + [
            'headcount' => null, 'dietary' => null, 'no_dietary' => false, 'needs_human' => false, 'important_note' => null, 'reply' => '',
        ])]]]])]);
    }

    public function test_ai_knows_a_person_is_chatting_and_can_stay_silent(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, 'Buenas tardes, soy Cyn');
        $this->aiDecides(['action' => 'stay_silent']);

        $this->assertNull($this->says('hola Cyn, un gusto'));
        $this->assertTrue((bool) $guest->fresh()->needs_reply);
        Http::assertSent(fn ($r) => collect($r['messages'])->where('role', 'system')->contains(fn ($m) => str_contains($m['content'], 'Una persona de la organización le escribió al invitado: Buenas tardes')));
    }

    public function test_ai_mistake_with_a_bare_yes_does_not_confirm(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, '¿es correcto tu número?');
        $this->aiDecides(['action' => 'confirm', 'reply' => '¡Qué alegría!']);

        $this->assertNull($this->says('si'));
        $this->assertSame('pending', $guest->fresh()->status);
    }

    public function test_ai_answers_event_questions_with_a_person_in_the_chat(): void
    {
        $guest = $this->makeGuest();
        $this->plannerWrites($guest, 'Hola Benjamin');
        $this->aiDecides(['action' => 'event_question', 'reply' => 'La vestimenta es formal.']);

        $this->assertStringContainsString('formal', $this->says('como hay que ir vestido?'));
    }

    public function test_other_numbers_are_not_taken_while_a_person_is_chatting(): void
    {
        $guest = $this->makeGuest(['status' => 'confirmed', 'conversation_state' => 'completed']);
        $this->plannerWrites($guest);

        $this->assertNull($this->says('ya transferí 500000 para el regalo'));
        $this->assertNull($guest->fresh()->document_number);
        $this->assertNotNull($this->says('mi cédula es 1234567'));
        $this->assertSame('1234567', $guest->fresh()->document_number);
    }

    public function test_ai_question_about_places_always_reaches_a_person(): void
    {
        $guest = $this->makeGuest();
        config()->set('services.openai.api_key', 'test');
        config()->set('whatsapp.ai_enabled', true);
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'action' => 'event_question', 'headcount' => null, 'dietary' => null, 'no_dietary' => false,
            'needs_human' => false, 'important_note' => null, 'reply' => 'Tu invitación es para 1 persona.',
        ])]]]])]);

        $this->says('yo tengo un valido para darle a alguien?');
        $this->assertTrue((bool) $guest->fresh()->needs_reply);
    }

    public function test_reminder_with_leftover_braces_is_not_sent(): void
    {
        $this->assertNull(WhatsAppMessage::bracesError(null));
        $this->assertNull(WhatsAppMessage::bracesError('Hola {nombre}, hasta el {fecha_limite}'));
        $this->assertStringContainsString('{28 de diciembre}', WhatsAppMessage::bracesError('hasta el {28 de diciembre}'));

        $guest = $this->makeGuest(['whatsapp_status' => 'sent']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (["/api/guests/{$guest->id}/reminder", "/api/events/{$guest->event_id}/send-bulk-queue"] as $url) {
            $this->postJson($url, ['mode' => 'reminder', 'text' => 'Confirmá hasta el {28 de diciembre}'])->assertStatus(422);
        }
        $this->assertNull($guest->fresh()->reminder_sent_at);
    }

    public function test_message_naming_another_guest_asks_before_sending(): void
    {
        $guest = $this->makeGuest(['whatsapp_status' => 'sent', 'whatsapp_channel' => 'baileys']);
        Guest::create(['event_id' => $guest->event_id, 'name' => 'Belén Ezquer', 'phone' => '595981999999', 'token' => 'TOK-CHAT-2']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Http::fake(['*' => Http::response(['responseExSave' => ['key' => ['id' => 'X']]])]);
        $url = "/api/guests/{$guest->id}/conversation";

        $this->postJson($url, ['message' => '¡Buenas Belen Ezquer! 👋 Te invito'])->assertStatus(409)->assertJson(['needs_confirmation' => true]);
        Http::assertNothingSent();

        $this->postJson($url, ['message' => '¡Buenas Belen Ezquer! 👋 Te invito', 'confirm_name' => true])->assertCreated();
        $this->postJson($url, ['message' => 'Hola Benjamin, ¿nos pasás tu cédula?'])->assertCreated();
    }

    public function test_app_gets_the_chats_waiting_for_a_person(): void
    {
        $guest = $this->makeGuest();
        $planner = User::find($guest->event->user_id);
        $url = '/api/messages/waiting';

        // Solved by the bot: nobody has to be told
        $this->says('1');
        $this->actingAs($planner, 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'waiting');

        $this->says('quiero hablar con alguien de la organización, hay estacionamiento?');
        $this->getJson($url)->assertJsonCount(1, 'waiting')
            ->assertJsonPath('waiting.0.guest_id', $guest->id)
            ->assertJsonPath('waiting.0.event_id', $guest->event_id)
            ->assertJsonPath('waiting.0.message_id', GuestMessage::where('direction', 'in')->max('id'));

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $this->getJson($url)->assertJsonCount(1, 'waiting');
        $this->actingAs(User::factory()->create(['role' => 'planner']), 'sanctum');
        $this->getJson($url)->assertJsonCount(0, 'waiting');
        $this->actingAs(User::factory()->create(['role' => 'hostess']), 'sanctum');
        $this->getJson($url)->assertForbidden();

        // Opened by someone: no longer waiting
        $this->actingAs($planner, 'sanctum');
        $guest->refresh()->update(['unread_messages' => 0]);
        $this->getJson($url)->assertJsonCount(0, 'waiting');
    }

    public function test_chats_are_listed_by_their_latest_message_like_whatsapp(): void
    {
        config()->set('whatsapp.bot_url', 'http://bot.test/lead');
        config()->set('whatsapp.baileys_daily_limit', 30);
        Http::fake(['bot.test/*' => Http::response(['responseExSave' => ['key' => ['id' => 'A', 'remoteJid' => 'x']]], 200)]);
        $guest = $this->makeGuest(['whatsapp_channel' => 'baileys']);
        $other = Guest::create(['event_id' => $guest->event_id, 'name' => 'Mario Olmedo', 'phone' => '595981000222', 'adults' => 1, 'status' => 'pending', 'token' => 'TOK-CHAT-2', 'whatsapp_channel' => 'baileys']);
        $this->actingAs(User::find($guest->event->user_id), 'sanctum');
        $order = fn () => array_column($this->getJson("/api/events/{$guest->event_id}/conversations")->assertOk()->json('conversations'), 'guest_id');

        // Waiting for a person
        $this->says('quiero hablar con alguien de la organización, hay estacionamiento?');
        $this->assertTrue((bool) $guest->fresh()->needs_reply);
        $this->assertSame([$guest->id], $order());

        // An invitation just sent goes first, above the one waiting
        $this->travel(1)->minutes();
        $this->postJson("/api/guests/{$other->id}/send-auto", ['skip_throttle' => true])->assertOk();
        $this->assertSame([$other->id, $guest->id], $order());

        // The guest writes again: up
        $this->travel(1)->minutes();
        $this->says('hola?');
        $this->assertSame([$guest->id, $other->id], $order());

        // Answered by hand from the panel: up
        $this->travel(1)->minutes();
        $this->postJson("/api/guests/{$other->id}/conversation", ['message' => 'Hola, ¿te llegó la invitación?'])->assertCreated();
        $this->assertSame([$other->id, $guest->id], $order());
    }

    // ─── Event that doesn't ask about the menu (rsvp_fields.bot_dietary) ───

    private function eventWithoutMenu(array $guest = [], bool $document = false): Guest
    {
        $guest = $this->makeGuest($guest);
        $guest->event->update(['rsvp_fields' => ['bot_document' => $document, 'bot_dietary' => false]]);
        return $guest;
    }

    public function test_bot_asks_the_menu_unless_it_is_turned_off(): void
    {
        $guest = $this->makeGuest(); // saved before the option existed
        $this->assertStringContainsString('restricción alimentaria', $this->says('1'));
        $this->assertSame('awaiting_dietary', $guest->fresh()->conversation_state);

        // Turned off with the question already made: that answer is still taken, "no" is not a cancellation
        $guest->event->update(['rsvp_fields' => ['bot_dietary' => false]]);
        $this->says('no');
        $this->assertSame(['confirmed', 'Sin restricciones'], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
    }

    // Confirmed and asked about the menu before the option was turned off
    private function askedBeforeTurningItOff(array $guest = [], bool $document = false): Guest
    {
        return $this->eventWithoutMenu($guest + [
            'status' => 'confirmed', 'conversation_state' => 'awaiting_dietary', 'confirmed_adults' => 1, 'confirmed_passes' => 1,
        ], $document);
    }

    public static function messagesToADroppedMenu(): array
    {
        return [['hola'], ['gracias'], ['👍'], ['a qué hora es?'], ['sí'], [str_repeat('Los queremos mucho. ', 20)]];
    }

    #[DataProvider('messagesToADroppedMenu')]
    public function test_turning_the_menu_off_also_stops_it_for_guests_already_asked(string $message): void
    {
        $guest = $this->askedBeforeTurningItOff();
        $this->assertStringNotContainsString('restricci', (string) $this->says($message));
        $this->assertSame(['confirmed', null], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
    }

    public function test_a_file_sent_to_a_dropped_menu_does_not_ask_it(): void
    {
        $this->askedBeforeTurningItOff();
        $reply = $this->postJson('/api/rsvp/incoming-whatsapp', ['phone' => '595981123456', 'message' => '', 'media_type' => 'audio', 'channel' => 'baileys'])->assertOk()->json('reply');
        $this->assertNotEmpty($reply);
        $this->assertStringNotContainsString('restricci', $reply);
    }

    public function test_a_late_menu_answer_is_saved_and_a_real_cancellation_still_works(): void
    {
        $guest = $this->askedBeforeTurningItOff();
        $this->says('soy celíaco');
        $this->assertSame(['confirmed', 'soy celíaco', 'completed'], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions, $guest->fresh()->conversation_state]);

        $guest->update(['conversation_state' => 'awaiting_dietary', 'dietary_restrictions' => null]);
        $this->says('no vamos a poder ir');
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_a_dropped_menu_goes_on_to_the_document(): void
    {
        $guest = $this->askedBeforeTurningItOff(document: true);
        $this->assertNull($this->says('👍')); // nothing sent: the step isn't lost
        $reply = $this->says('hola');
        $this->assertStringContainsString('número de cédula', $reply);
        $this->assertStringNotContainsString('finaliz', $reply);
        $this->assertStringNotContainsString('restricci', $reply);
        $this->assertSame('awaiting_document', $guest->fresh()->conversation_state);
        $this->says('1234567');
        $this->assertSame(['1234567', 'completed'], [$guest->fresh()->document_number, $guest->fresh()->conversation_state]);
    }

    public function test_ai_yes_to_a_dropped_menu_does_not_restart_the_confirmation(): void
    {
        $guest = $this->askedBeforeTurningItOff(['adults' => 3, 'confirmed_adults' => 2, 'confirmed_passes' => 2]);
        $this->aiDecides(['action' => 'confirm', 'reply' => '¡Te esperamos!']);
        $this->assertStringContainsString('¡Te esperamos!', $this->says('sí, dale, ahí estaremos'));
        $this->assertSame([2, 'completed'], [(int) $guest->fresh()->confirmed_passes, $guest->fresh()->conversation_state]);
    }

    public static function aiActions(): array
    {
        return [['event_question'], ['clarify'], ['human_handoff'], ['request_qr'], ['decline']];
    }

    #[DataProvider('aiActions')]
    public function test_ai_never_asks_the_menu_whatever_it_decides(string $action): void
    {
        $this->eventWithoutMenu(['status' => 'confirmed', 'conversation_state' => 'completed', 'confirmed_adults' => 1, 'confirmed_passes' => 1]);
        $this->aiDecides(['action' => $action, 'reply' => 'Es a las 21, ¿tenés alguna restricción alimentaria? (celíaco, vegetariano…). Contanos, o respondé *Ninguna*.']);
        $reply = $this->says('buenas, una consulta sobre la fiesta');
        $this->assertStringContainsString('Es a las 21', $reply);
        $this->assertDoesNotMatchRegularExpression('/restricci|celíaco|Ninguna/u', $reply);
    }

    public function test_only_the_menu_question_is_removed_from_the_ai_text(): void
    {
        foreach ([
            '¿Tenés alguna restricción alimentaria?' => '',
            "¡Genial!\n\n🍽️ Una última cosita: ¿tenés alguna restricción alimentaria?" => '¡Genial!',
            'Es a las 21. Contanos si tenés alguna alergia.' => 'Es a las 21.',
            'Anotamos que sos celíaco. ¿Vas a venir?' => 'Anotamos que sos celíaco. ¿Vas a venir?',
            'Es a las 21.30 en el salón. ¡Te esperamos!' => 'Es a las 21.30 en el salón. ¡Te esperamos!',
        ] as $said => $sent) {
            $this->assertSame($sent, \App\Services\GuestMessages::withoutMenuQuestion($said));
        }
    }

    public function test_without_the_menu_question_the_chat_ends_after_confirming(): void
    {
        $guest = $this->eventWithoutMenu();
        $reply = $this->says('1');

        $this->assertStringNotContainsString('restricción', $reply);
        $this->assertStringContainsString('finaliza acá', $reply);
        $this->assertSame(['confirmed', 'completed', null], [$guest->fresh()->status, $guest->fresh()->conversation_state, $guest->fresh()->dietary_restrictions]);
    }

    public function test_without_the_menu_question_a_group_says_how_many_and_then_the_document(): void
    {
        $guest = $this->eventWithoutMenu(['adults' => 3], document: true);
        $this->assertStringContainsString('¿Cuántos van a ir?', $this->says('1'));

        $reply = $this->says('2');
        $this->assertStringNotContainsString('restricción', $reply);
        $this->assertStringNotContainsString('finaliza acá', $reply);
        $this->assertStringContainsString('número de cédula', $reply);
        $this->assertSame(['awaiting_document', 2], [$guest->fresh()->conversation_state, (int) $guest->fresh()->confirmed_passes]);

        $this->says('1234567');
        $this->assertSame(['completed', '1234567'], [$guest->fresh()->conversation_state, $guest->fresh()->document_number]);
    }

    public function test_ai_does_not_ask_the_menu_when_it_is_turned_off(): void
    {
        $guest = $this->eventWithoutMenu();
        $this->aiDecides(['action' => 'confirm', 'reply' => '¡Qué alegría! ¿Tenés alguna restricción alimentaria?']);
        $reply = $this->says('sí, ahí voy a estar');

        $this->assertStringNotContainsString('restricción', $reply);
        $this->assertSame(['confirmed', 'completed'], [$guest->fresh()->status, $guest->fresh()->conversation_state]);
        Http::assertSent(fn ($r) => str_contains($r->body(), 'ESTE EVENTO NO PREGUNTA POR EL MEN'));
    }

    public function test_ai_saves_a_restriction_told_without_asking_but_not_a_plain_no(): void
    {
        $guest = $this->eventWithoutMenu(['status' => 'confirmed', 'conversation_state' => 'completed', 'confirmed_adults' => 1, 'confirmed_passes' => 1]);
        $this->aiDecides(['action' => 'save_dietary', 'no_dietary' => true, 'reply' => '¡Gracias!']);
        $this->says('no, nada más');
        $this->assertNull($guest->fresh()->dietary_restrictions);
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public function test_ai_saves_a_restriction_the_guest_tells(): void
    {
        $guest = $this->eventWithoutMenu(['status' => 'confirmed', 'conversation_state' => 'completed', 'confirmed_adults' => 1, 'confirmed_passes' => 1]);
        $this->aiDecides(['action' => 'save_dietary', 'dietary' => 'Celíaco', 'reply' => 'Anotado']);
        $this->says('ah, soy celíaco');
        $this->assertSame('Celíaco', $guest->fresh()->dietary_restrictions);
    }

    public function test_the_options_are_saved_when_creating_and_editing_the_event(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $data = ['title' => 'Boda', 'couple_names' => 'Ana & Luis', 'user_id' => User::factory()->create(['role' => 'planner'])->id];

        $id = $this->postJson('/api/events', $data + ['rsvp_fields' => ['bot_dietary' => false, 'bot_document' => true]])->assertCreated()->json('event.id');
        $event = Event::find($id);
        $this->assertFalse($event->botAsksDietary());
        $this->assertTrue($event->asksOnRsvp('bot_document'));

        // Edited without saying anything about it: stays as it was
        $this->putJson("/api/event/{$id}", ['title' => 'Otra'])->assertOk();
        $this->putJson("/api/event/{$id}", ['rsvp_fields' => ['bot_document' => false]])->assertOk();
        $this->assertFalse($event->fresh()->botAsksDietary());
        $this->putJson("/api/event/{$id}", ['rsvp_fields' => ['bot_dietary' => true]])->assertOk();
        $this->assertTrue($event->fresh()->botAsksDietary());

        $default = $this->postJson('/api/events', $data)->assertCreated()->json('event.id');
        $this->assertTrue(Event::find($default)->botAsksDietary());
        $this->assertFalse(Event::find($default)->asksOnRsvp('bot_document'));
    }
}
