<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use App\Services\ExternalInvitation;
use App\Services\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The client's digital invitation was made elsewhere: the bot reminds its link and collects the chosen data. */
class ExternalInvitationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://invitaciones.test/ana-y-luis';
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach ([
            'automation' => true, 'webhook_secret' => null, 'cloud.enabled' => true, 'cloud.phone_number_id' => '123', 'cloud.token' => 't',
            'cloud.business_account_id' => null, 'cloud.templates.invitation' => 'invitacion_evento', 'cloud.templates.notice' => 'aviso_mensaje',
            'cloud.templates.reminder' => 'recordatorio_evento', 'baileys_daily_limit' => 0, 'cloud_daily_limit' => 250,
        ] as $key => $value) {
            config()->set("whatsapp.{$key}", $value);
        }
        config()->set('services.openai.api_key', null);
        $this->event = Event::create([
            'user_id' => User::factory()->create(['role' => 'planner'])->id, 'title' => 'Boda', 'couple_names' => 'Ana & Luis',
            'event_type' => 'boda', 'event_date' => now()->addMonth()->toDateString(), 'status' => 'active', 'is_enabled' => true,
            'whatsapp_channel' => 'cloud', 'external_invitation_url' => self::URL,
            'rsvp_fields' => ['bot_document' => true, 'bot_dietary' => true],
        ]);
    }

    private function guest(array $more = []): Guest
    {
        return Guest::create($more + [
            'event_id' => $this->event->id, 'name' => 'Carlos Pérez', 'phone' => '595981123456', 'adults' => 1,
            'status' => 'pending', 'whatsapp_status' => 'sent', 'whatsapp_channel' => 'cloud',
        ])->fresh();
    }

    private function asks(bool $document, bool $dietary): void
    {
        $this->event->update(['rsvp_fields' => ['bot_document' => $document, 'bot_dietary' => $dietary]]);
    }

    private function says(string $message): ?string
    {
        return $this->postJson('/api/rsvp/incoming-whatsapp', ['phone' => '595981123456', 'message' => $message, 'channel' => 'baileys'])
            ->assertOk()->json('reply');
    }

    public function test_first_message_asks_what_is_configured_and_missing(): void
    {
        $guest = $this->guest();
        $text = fn () => WhatsAppMessage::build($guest->fresh());
        $this->assertStringContainsString(self::URL, $text());
        $this->assertStringContainsString('número de cédula', $text());
        $this->assertStringContainsString('Después te preguntamos por la comida', $text());
        $this->assertStringNotContainsString('/confirmar/', $text());

        $this->asks(true, false);
        $this->assertStringNotContainsString('comida', $text());
        $this->asks(false, true);
        $this->assertStringContainsString('restricción alimentaria', $text());
        $this->assertStringNotContainsString('cédula', $text());
        $this->asks(false, false);
        $this->assertStringContainsString('*2* — No voy a poder', $text());
        $this->assertStringNotContainsString('Si venís', $text());
        $this->assertStringContainsString(self::URL, $text());

        // Already in the Excel: not asked again
        $this->asks(true, false);
        $guest->update(['document_number' => '1234567']);
        $this->assertStringNotContainsString('cédula', $text());

        // An edited text without the link still carries it
        $this->event->update(['external_invitation_text' => 'Hola {nombre}, mirá la invitación']);
        $this->assertStringContainsString("Hola Carlos Pérez, mirá la invitación\n\n💌 " . self::URL, $text());
    }

    public function test_collects_both_data_and_reminds_the_link(): void
    {
        $guest = $this->guest();
        $reply = $this->says('Hola, mi cédula es 1.234.567');
        $this->assertStringContainsString('*1234567*', $reply);
        $this->assertStringContainsString('restricción alimentaria', $reply);
        $this->assertSame('1234567', $guest->fresh()->document_number);
        // The data confirms the invitation, even if the menu is never answered
        $this->assertStringContainsString('quedó *confirmada*', $reply);
        $this->assertSame('confirmed', $guest->fresh()->status);

        $reply = $this->says('No, ninguna');
        $this->assertStringNotContainsString('quedó *confirmada*', $reply);
        $this->assertStringContainsString(self::URL, $reply);
        $guest->refresh();
        $this->assertSame('Sin restricciones', $guest->dietary_restrictions);
        $this->assertSame('confirmed', $guest->status);
        $this->assertFalse((bool) $guest->needs_reply);
        $this->assertNull($this->says('Gracias!'));

        // After everything, a question still gets the link
        $this->assertStringContainsString(self::URL, $this->says('¿A qué hora es?'));
        $this->assertTrue((bool) $guest->fresh()->needs_reply);
    }

    public function test_diet_alone_and_food_said_at_any_moment(): void
    {
        $this->asks(false, true);
        $guest = $this->guest();
        $this->says('no como mariscos');
        $this->assertSame('no como mariscos', $guest->fresh()->dietary_restrictions);

        $this->asks(true, true);
        $guest->refresh()->update(['dietary_restrictions' => null]);
        $this->says('1234567 y soy celíaca');
        $guest->refresh();
        $this->assertSame('1234567', $guest->document_number);
        $this->assertSame('soy celíaca', $guest->dietary_restrictions);
    }

    public function test_no_is_only_a_diet_answer_when_that_is_what_was_asked(): void
    {
        $guest = $this->guest();
        $this->asks(false, true);
        $this->says('no');
        $this->assertSame(['declined', null], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
        $guest->refresh()->update(['status' => 'confirmed']);
        $this->says('no');
        $this->assertSame(['confirmed', 'Sin restricciones'], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
        $guest->refresh()->update(['dietary_restrictions' => null]);
        $this->says('la página no abre');
        $this->assertNull($guest->fresh()->dietary_restrictions);
    }

    public function test_data_confirms_the_whole_invitation_with_its_pass_once(): void
    {
        $this->asks(true, false);
        $guest = $this->guest(['adults' => 2, 'children' => 1]);
        $data = $this->postJson('/api/rsvp/incoming-whatsapp', ['phone' => '595981123456', 'message' => '1234567', 'channel' => 'baileys'])->json();
        $this->assertStringContainsString('para *3 personas*', $data['reply']);
        $this->assertStringContainsString(urlencode($guest->token), $data['media_url']);
        $guest->refresh();
        $this->assertSame(['confirmed', 3, 2, 1], [$guest->status, (int) $guest->confirmed_passes, (int) $guest->confirmed_adults, (int) $guest->confirmed_children]);
        $this->assertNull($this->says('1234567'));
    }

    public function test_data_does_not_confirm_who_is_not_coming_or_not_sure(): void
    {
        $this->asks(true, false);
        $guest = $this->guest();
        $this->says('Mi cédula es 1234567 pero no voy a poder ir');
        $this->assertSame(['declined', '1234567'], [$guest->fresh()->status, $guest->fresh()->document_number]);

        $guest->refresh()->update(['document_number' => null, 'status' => 'pending']);
        $this->says('1234567, todavía no sé si voy');
        $this->assertSame('pending', $guest->fresh()->status);

        $guest->refresh()->update(['document_number' => null, 'status' => 'declined']);
        $this->says('1234567');
        $this->assertSame('declined', $guest->fresh()->status);
        $this->assertTrue((bool) $guest->fresh()->needs_reply);
    }

    public function test_options_yes_and_no(): void
    {
        $this->asks(true, false);
        $guest = $this->guest();
        $this->assertStringContainsString('Anotamos que no vas a poder venir', $this->says('2'));
        $this->assertSame('declined', $guest->fresh()->status);
        $this->assertNull($this->says('no voy'));

        // Changes their mind: confirmed, and the ID number is asked
        $reply = $this->says('1');
        $this->assertStringContainsString('quedó *confirmada*', $reply);
        $this->assertStringContainsString('número de cédula', $reply);
        $this->assertStringNotContainsString('No voy a poder', $reply);
        $this->assertSame('confirmed', $guest->fresh()->status);

        // "2" from someone confirmed may be two people
        $this->says('2');
        $this->assertSame('confirmed', $guest->fresh()->status);
        $this->says('Al final no voy a poder ir');
        $this->assertSame(['declined', 0], [$guest->fresh()->status, (int) $guest->fresh()->confirmed_passes]);
    }

    public function test_option_and_document_together(): void
    {
        $this->asks(true, false);
        foreach (["1 1234567" => '1234567', "1\n1.234.567" => '1234567', '1 234 567' => '1234567', '1.234.567' => '1234567', '1️⃣ 7654321' => '7654321'] as $message => $document) {
            Guest::query()->delete();
            $guest = $this->guest();
            $this->says($message);
            $this->assertSame(['confirmed', $document], [$guest->fresh()->status, $guest->fresh()->document_number], $message);
        }
    }

    public function test_unsure_or_food_is_not_an_answer_and_headcount_counts(): void
    {
        $this->asks(true, true);
        $guest = $this->guest(['adults' => 4]);
        $this->says('capaz que voy');
        $this->assertSame('pending', $guest->fresh()->status);
        $this->says('Vamos 3');
        $this->assertSame(['confirmed', 3], [$guest->fresh()->status, (int) $guest->fresh()->confirmed_passes]);
        $this->says('no voy a poder comer mariscos');
        $this->assertSame(['confirmed', 'no voy a poder comer mariscos'], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
    }

    public function test_keeps_taking_the_attendance_while_a_person_chats(): void
    {
        $guest = $this->guest();
        \App\Models\GuestMessage::logOutgoing($guest, '¿Tu nombre está bien escrito?', 'planner');
        $this->assertNull($this->says('si'));
        $this->assertSame('pending', $guest->fresh()->status);
        $this->says('No voy a poder ir');
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_questions_get_the_link_without_repeating_forever(): void
    {
        $this->guest();
        $first = $this->says('¿Dónde es?');
        $this->assertStringContainsString(self::URL, $first);
        $this->assertStringContainsString('número de cédula', $first);
        $this->assertStringContainsString('Le pasamos tu consulta', $this->says('y puedo llevar a mi primo?'));
        $this->assertNull($this->says('hola??'));
        // It is still listening
        $this->assertStringContainsString('*7654321*', $this->says('7654321'));
    }

    public function test_only_asks_nothing_when_nothing_is_configured(): void
    {
        $this->asks(false, false);
        $guest = $this->guest();
        $reply = $this->says('1234567');
        $this->assertNull($guest->fresh()->document_number);
        $this->assertStringContainsString(self::URL, $reply);
        $this->assertStringNotContainsString('cédula', $reply);
    }

    private function noAttendance(): void
    {
        $this->event->update(['rsvp_fields' => ['bot_attendance' => false] + $this->event->rsvp_fields]);
    }

    private function ai(array $decision): void
    {
        config()->set('services.openai.api_key', 'test');
        config()->set('whatsapp.ai_enabled', true);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::preventStrayRequests();
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode($decision + [
            'headcount' => null, 'dietary' => null, 'no_dietary' => false, 'needs_human' => false, 'important_note' => null, 'reply' => 'Texto de la IA',
        ])]]]])]);
    }

    public function test_official_number_uses_the_approved_invitation_with_its_buttons_and_the_link(): void
    {
        Cache::put('wa:templates', [['name' => 'invitacion_evento', 'language' => 'es', 'status' => 'APPROVED', 'components' => [
            ['type' => 'BODY', 'text' => 'Hola {{1}}! {{2}} Lugar: {{3}} Lugares: {{4}}'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí'], ['type' => 'QUICK_REPLY', 'text' => 'No']]],
        ]]]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'w1']]])]);
        $this->event->update(['location' => 'Salón X']);
        $guest = $this->guest(['whatsapp_status' => 'not_sent']);
        (new SendWhatsAppMessageJob($guest->id, 'invitation'))->handle();
        $values = fn ($r) => array_column($r->data()['template']['components'][0]['parameters'], 'text');
        Http::assertSent(fn ($r) => $r->data()['template']['name'] === 'invitacion_evento' && count($r->data()['template']['components']) === 3
            && $values($r)[2] === 'Salón X · Todos los datos están en tu invitación digital: ' . self::URL);
        $this->assertStringContainsString("[ Sí ]\n[ No ]", $guest->messages()->latest('id')->first()->body);

        Cache::forget('wa:cloud:next_at');
        (new SendWhatsAppMessageJob($guest->id, 'reminder'))->handle();
        Http::assertSent(fn ($r) => str_starts_with($values($r)[1], 'Te recordamos que Ana & Luis te invitan'));

        $this->actingAs($this->event->planner, 'sanctum');
        $preview = $this->postJson("/api/events/{$this->event->id}/reminder-preview", ['guest_ids' => [$guest->id]])->json('guests.0');
        $this->assertTrue($preview['buttons']);
        $this->assertStringContainsString(self::URL, $preview['preview']);
    }

    public function test_without_the_attendance_only_the_data_is_asked(): void
    {
        $this->asks(false, true);
        $this->noAttendance();
        $guest = $this->guest();
        $text = WhatsAppMessage::build($guest);
        $this->assertStringNotContainsString('No voy a poder', $text);
        $this->assertStringContainsString('restricción alimentaria', $text);
        $this->assertStringNotContainsString('No voy a poder', \App\Services\LocationNotice::template($this->event->fresh(), 'pending'));

        // "No" answers what was asked: the food
        $this->says('no');
        $this->assertSame(['confirmed', 'Sin restricciones'], [$guest->fresh()->status, $guest->fresh()->dietary_restrictions]);
        $guest->refresh()->update(['status' => 'pending']);
        $this->assertFalse(ExternalInvitation::needsReminder($guest->fresh()));
        $guest->update(['dietary_restrictions' => null]);
        $this->says('Lamentablemente no voy a poder ir');
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_ai_answers_knowing_the_settings_and_never_gets_the_document(): void
    {
        $guest = $this->guest();
        $this->ai(['action' => 'event_question', 'reply' => 'Es de noche.']);
        $this->assertStringContainsString('*1234567*', $this->says('mi cédula es 1234567'));
        Http::assertNothingSent();

        $reply = $this->says('es de noche la fiesta?');
        $this->assertStringContainsString('Es de noche.', $reply);
        $this->assertStringContainsString(self::URL, $reply);
        $this->assertStringContainsString('restricción alimentaria', $reply);
        $this->assertFalse((bool) $guest->fresh()->needs_reply);
        Http::assertSent(fn ($r) => str_contains($all = json_encode($r['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::URL)
            && str_contains($all, 'le falta: restricciones alimentarias') && str_contains($all, '[cédula]') && !str_contains($all, '1234567'));
        // What is missing isn't repeated in every answer
        $this->assertStringNotContainsString('restricción alimentaria', $this->says('y hay música?'));
    }

    public function test_ai_decisions_follow_the_rules_of_the_system(): void
    {
        $this->asks(true, true);
        $guest = $this->guest(['adults' => 4]);
        $this->ai(['action' => 'confirm', 'headcount' => 2, 'dietary' => '1 celíaco']);
        $reply = $this->says('contá con nosotros dos, uno es celíaco');
        $this->assertStringNotContainsString('Texto de la IA', $reply);
        $this->assertStringContainsString('número de cédula', $reply);
        $guest->refresh();
        $this->assertSame(['confirmed', 2, '1 celíaco'], [$guest->status, (int) $guest->confirmed_passes, $guest->dietary_restrictions]);

        // More people than invited: a person
        $this->ai(['action' => 'update_headcount', 'headcount' => 9]);
        $this->says('al final somos nueve');
        $this->assertSame(2, (int) $guest->fresh()->confirmed_passes);
        $this->assertTrue((bool) $guest->fresh()->needs_reply);

        // "No voy a poder llegar temprano" isn't a no
        $this->ai(['action' => 'human_handoff', 'needs_human' => true]);
        $this->says('no voy a poder llegar temprano pero voy');
        $this->assertSame('confirmed', $guest->fresh()->status);

        $this->ai(['action' => 'decline']);
        $this->assertStringContainsString('no vas a poder venir', $this->says('se nos complicó, nos surgió un viaje'));
        $this->assertSame('declined', $guest->fresh()->status);
    }

    public function test_ai_mistakes_fall_back_to_the_fixed_rules(): void
    {
        $guest = $this->guest();
        $this->ai(['action' => 'confirm']);
        $this->says('capaz que voy');
        $this->assertSame('pending', $guest->fresh()->status);

        // A made up link never reaches the guest
        $this->ai(['action' => 'event_question', 'reply' => 'Mirá https://otra.test/boda']);
        $reply = $this->says('¿dónde es?');
        $this->assertStringNotContainsString('otra.test', $reply);
        $this->assertStringContainsString(self::URL, $reply);

        // The buttons never depend on OpenAI
        $this->ai(['action' => 'decline']);
        $this->says('1');
        Http::assertNothingSent();
        $this->assertSame('confirmed', $guest->fresh()->status);
    }

    public function test_official_number_sends_the_notice_when_the_attendance_is_not_asked(): void
    {
        $this->noAttendance();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'w1']]])]);
        $guest = $this->guest(['whatsapp_status' => 'not_sent']);
        (new SendWhatsAppMessageJob($guest->id, 'invitation'))->handle();
        $this->assertSame('sent', $guest->fresh()->whatsapp_status);

        Http::assertSent(function ($request) {
            $template = $request->data()['template'];
            $text = collect($template['components'][0]['parameters'])->last()['text'];
            return $template['name'] === 'aviso_mensaje' && count($template['components']) === 1
                && str_contains($text, self::URL) && str_contains($text, 'número de cédula') && !str_contains($text, 'Hola');
        });
        $this->assertStringNotContainsString('Ver invitación', $guest->messages()->latest('id')->first()->body);
    }

    public function test_reminder_only_for_guests_with_data_missing(): void
    {
        Queue::fake();
        $this->event->update(['rsvp_deadline_date' => now()->subDay()->toDateString()]); // no deadline for this
        $a = $this->guest(['conversation_state' => 'completed']);
        $b = $this->guest(['phone' => '595981000002', 'status' => 'confirmed', 'document_number' => '1111111']); // menu missing
        $done = $this->guest(['phone' => '595981000003', 'document_number' => '2222222', 'dietary_restrictions' => 'Vegano']);
        $no = $this->guest(['phone' => '595981000004', 'status' => 'declined']);
        $done->update(['status' => 'confirmed']);
        $this->actingAs($this->event->planner, 'sanctum');
        $ids = [$a->id, $b->id, $done->id, $no->id];

        $preview = $this->postJson("/api/events/{$this->event->id}/reminder-preview", ['guest_ids' => [$a->id, $b->id]])->assertOk()->json();
        $this->assertTrue($preview['external']);
        $this->assertStringContainsString('{pedido}', $preview['default_text']);
        $this->assertStringContainsString('cédula', $preview['guests'][0]['vars']['pedido']);

        $this->postJson("/api/events/{$this->event->id}/send-bulk-queue", ['mode' => 'reminder', 'guest_ids' => $ids])
            ->assertOk()->assertJsonPath('count', 2);
        $this->postJson("/api/guests/{$done->id}/reminder")->assertStatus(422);
        $this->assertSame('completed', $a->fresh()->conversation_state);
    }

    public function test_reminder_job_sends_the_text_and_skips_who_already_gave_it(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'w1']]])]);
        $guest = $this->guest();
        (new SendWhatsAppMessageJob($guest->id, 'reminder', 'Hola {nombre}! Nos falta algo: {pedido} Mirá {link}'))->handle();
        Http::assertSent(fn ($r) => $r->data()['template']['name'] === 'aviso_mensaje'
            && str_starts_with(collect($r->data()['template']['components'][0]['parameters'])->last()['text'], 'Nos falta algo: Respondé este mensaje con: · *1*'));
        $this->assertSame(1, (int) $guest->fresh()->reminder_count);

        $guest->update(['document_number' => '1234567', 'dietary_restrictions' => 'Vegano', 'status' => 'confirmed']);
        Cache::forget('wa:cloud:next_at');
        (new SendWhatsAppMessageJob($guest->id, 'reminder'))->handle();
        Http::assertSentCount(1);
    }

    public function test_no_automatic_decline_and_our_own_invitation_goes_first(): void
    {
        $guest = $this->guest();
        $this->event->update(['rsvp_deadline_date' => now()->subDay()->toDateString()]);
        $this->artisan('rsvp:process-deadlines')->assertSuccessful();
        $this->assertSame('pending', $guest->fresh()->status);

        $this->event->update(['digital_invitation_addon' => true]);
        $this->assertFalse($this->event->fresh()->usesExternalInvitation());
        $this->assertStringContainsString('/confirmar/', WhatsAppMessage::build($guest->fresh()));
    }

    public function test_saving_the_settings(): void
    {
        $url = "/api/event/{$this->event->id}";
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        $this->putJson($url, ['external_invitation_url' => 'invita.me/boda?x=1', 'external_invitation_text' => 'Hola {nombre} {link}'])->assertOk();
        $this->assertSame('https://invita.me/boda?x=1', $this->event->fresh()->external_invitation_url);
        $this->putJson($url, ['title' => 'Otro'])->assertOk();
        $this->assertSame('https://invita.me/boda?x=1', $this->event->fresh()->external_invitation_url);
        $this->putJson($url, ['external_invitation_url' => 'no es un link'])->assertStatus(422);
        $this->putJson($url, ['external_invitation_url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->putJson($url, ['external_invitation_text' => 'Hola {invitado}'])->assertStatus(422);

        $this->postJson('/api/events', [
            'title' => 'Nuevo', 'couple_names' => 'Eva', 'user_id' => $this->event->user_id, 'external_invitation_url' => self::URL,
        ])->assertCreated()->assertJsonPath('event.external_invitation_url', self::URL);

        $this->actingAs($this->event->planner, 'sanctum')->putJson($url, ['external_invitation_url' => 'https://otro.test']);
        $this->assertSame('https://invita.me/boda?x=1', $this->event->fresh()->external_invitation_url);
        $this->actingAs($admin, 'sanctum')->putJson($url, ['external_invitation_url' => null])->assertOk();
        $this->assertFalse($this->event->fresh()->usesExternalInvitation());
    }
}
