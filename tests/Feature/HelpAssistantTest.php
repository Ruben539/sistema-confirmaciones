<?php

namespace Tests\Feature;

use App\Models\CasitaEvent;
use App\Models\Event;
use App\Models\Guest;
use App\Models\HelpQuestion;
use App\Models\User;
use App\Services\HelpAssistant;
use App\Services\HelpData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HelpAssistantTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): User
    {
        $this->actingAs($user = User::factory()->create(['role' => $role, 'is_active' => true]));
        return $user;
    }

    private function aiAnswers(string $kind = 'answered', ?string $screen = null, string $answer = 'Tocá **Agregar Uno**.'): void
    {
        config()->set('services.openai.api_key', 'test');
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(compact('kind', 'answer', 'screen'))]]]])]);
    }

    public function test_every_topic_of_the_guide_is_well_written(): void
    {
        preg_match_all('/^## (.+)$/m', file_get_contents(resource_path('help/guia.md')), $m);
        foreach ($m[1] as $header) {
            $parts = array_map('trim', explode('|', $header));
            $this->assertCount(3, $parts, $header);
            $this->assertTrue($parts[1] === '-' || isset(HelpAssistant::SCREENS[$parts[1]]), $header);
            $this->assertSame([], array_diff(array_map('trim', explode(',', $parts[2])), HelpAssistant::ROLES), $header);
        }
        // Every screen is explained to somebody
        $this->assertSame([], array_diff_key(HelpAssistant::SCREENS, HelpAssistant::screensFor('admin')));
        foreach (HelpAssistant::ROLES as $role) {
            foreach (HelpAssistant::topics($role) as $topic) {
                $this->assertNotSame('', $topic['text'], $topic['title']);
                $this->assertDoesNotMatchRegularExpression('/^\[/m', $topic['text']);
            }
        }
    }

    public function test_each_role_only_gets_its_part_of_the_guide(): void
    {
        $this->assertSame(['guests', 'bracelets', 'app'], array_values(array_intersect(array_keys(HelpAssistant::SCREENS), array_keys(HelpAssistant::screensFor('hostess')))));
        $planner = json_encode(HelpAssistant::topics('planner'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Casita', $planner);
        $this->assertStringNotContainsString('queue:work', $planner);
        $this->assertStringContainsString('La ubicación la cambia el administrador', $planner);
        $this->assertArrayNotHasKey('event_settings', HelpAssistant::screensFor('planner'));
    }

    public function test_the_answer_comes_with_a_screen_of_that_role(): void
    {
        $this->signIn('planner');
        $this->aiAnswers(screen: 'guests');
        $this->postJson('/api/help/ask', ['question' => '¿Cómo agrego un invitado?', 'screen' => 'guests'])->assertOk()
            ->assertJson(['kind' => 'answered', 'screen' => ['id' => 'guests', 'label' => 'Lista de Invitados']]);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'está ahora en la pantalla «Lista de Invitados»'));
        $this->assertSame(0, HelpQuestion::count());
    }

    public function test_a_screen_of_another_role_is_not_offered(): void
    {
        $this->signIn('hostess');
        $this->aiAnswers(screen: 'planners');
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertOk()->assertJson(['screen' => null]);
        Http::assertSent(fn ($r) => !str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Planners & Planes'));
    }

    public function test_personal_data_is_not_sent_nor_saved_and_the_gap_is_noted_once(): void
    {
        $this->signIn('planner');
        $this->aiAnswers('not_in_guide', null, 'Todavía no tengo esa información.');
        $question = '¿Se puede firmar con 0981 123-456, cédula 1.234.567 o ana@correo.com?';
        $this->postJson('/api/help/ask', ['question' => $question, 'history' => [['role' => 'user', 'content' => 'soy 7654321']]])->assertOk();
        $this->postJson('/api/help/ask', ['question' => $question])->assertOk();

        Http::assertSent(fn ($r) => !preg_match('/123-456|1\.234\.567|7654321|ana@/', json_encode($r->data()['messages'], JSON_UNESCAPED_UNICODE)));
        $this->assertSame([1, 2], [HelpQuestion::count(), HelpQuestion::first()->times]);
        $this->assertSame('¿Se puede firmar con [número], cédula [número] o [correo]?', HelpQuestion::first()->question);
    }

    public function test_only_the_admin_sees_and_removes_the_questions(): void
    {
        HelpQuestion::record('planner', 'tables', '¿Algo?');
        $id = HelpQuestion::first()->id;
        foreach (['planner', 'hostess'] as $role) {
            $this->signIn($role);
            $this->getJson('/api/help/questions')->assertForbidden();
            $this->deleteJson("/api/help/questions/{$id}")->assertForbidden();
        }
        $this->signIn('admin');
        $this->getJson('/api/help/questions')->assertOk()->assertJsonPath('questions.0.screen', 'Distribución de Mesas');
        $this->deleteJson("/api/help/questions/{$id}")->assertOk();
        $this->assertSame(0, HelpQuestion::count());
    }

    public function test_daily_limit_and_failures(): void
    {
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertUnauthorized();

        $this->signIn('planner');
        config()->set('services.openai.api_key', null);
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertStatus(503);

        config()->set('services.openai.api_key', 'test');
        config()->set('services.openai.help_daily_limit', 1);
        $ok = Http::response(['choices' => [['message' => ['content' => json_encode(['kind' => 'answered', 'answer' => 'Hola', 'screen' => null])]]]]);
        Http::fake(['*/chat/completions' => Http::sequence()->push('error', 500)->pushResponse($ok)]);
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertStatus(503); // a failure doesn't count
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertOk();
        $this->postJson('/api/help/ask', ['question' => 'hola'])->assertStatus(429);
    }

    // ───────── Figures ─────────

    private function aiPicks(array $queries, ?string $from = null, ?string $to = null): void
    {
        config()->set('services.openai.api_key', 'test');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(
            ['kind' => 'data', 'answer' => 'Son 999', 'screen' => null] + compact('queries', 'from', 'to')
        )]]]])]);
    }

    private function eventOf(User $planner): Event
    {
        $event = Event::create(['user_id' => $planner->id, 'title' => 'Boda', 'couple_names' => 'Ana y Luis', 'event_type' => 'boda',
            'event_date' => now()->addDays(30)->toDateString(), 'location' => 'Salón Azul', 'max_guests' => 100, 'plan_type' => 'initial', 'status' => 'active', 'is_enabled' => true]);
        foreach ([['Marta Gómez', 'confirmed', 3, 'sent'], ['Pedro Ruiz', 'pending', 2, 'not_sent'], ['Sara Paz', 'declined', 1, 'sent']] as $i => [$name, $status, $passes, $sent]) {
            Guest::create(['event_id' => $event->id, 'name' => $name, 'phone' => "59598111222{$i}", 'passes' => $passes, 'adults' => $passes, 'status' => $status,
                'confirmed_passes' => $status === 'confirmed' ? $passes : 0, 'confirmed_adults' => $status === 'confirmed' ? $passes : 0,
                'whatsapp_status' => $sent, 'token' => "tok{$i}", 'dietary_restrictions' => $i === 0 ? 'Celíaco' : null]);
        }
        return $event;
    }

    public function test_figures_are_written_by_the_system_and_match_the_screen(): void
    {
        $event = $this->eventOf($this->signIn('planner'));
        $stats = $this->getJson("/api/events/{$event->id}/guests")->assertOk()->json('stats');
        $this->aiPicks(['guest_status', 'sending']);
        $res = $this->postJson('/api/help/ask', ['question' => '¿Cuántos confirmaron?', 'event_id' => $event->id])->assertOk()
            ->assertJson(['kind' => 'data', 'screen' => ['id' => 'guests']]);
        $this->assertSame(1, $stats['confirmed_guests']);
        $this->assertStringContainsString("**Ana y Luis**\nConfirmaron **{$stats['confirmed_guests']} de {$stats['total_guests']}** invitaciones ({$stats['confirmed_passes']} personas)", $res['answer']);
        $this->assertStringContainsString('**1** invitación sin enviar', $res['answer']);
        $this->assertStringNotContainsString('999', $res['answer']);

        // Nothing of the event reaches OpenAI
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => !preg_match('/Ana y Luis|Marta|Pedro|Salón Azul|59598111/u', json_encode($r->data(), JSON_UNESCAPED_UNICODE)));
    }

    public function test_every_query_answers_for_its_roles(): void
    {
        $admin = $this->signIn('admin');
        $planner = User::factory()->create(['role' => 'planner', 'is_active' => true]);
        $event = $this->eventOf($planner);
        $empty = Event::create(['user_id' => $planner->id, 'title' => 'Vacío', 'status' => 'active', 'is_enabled' => true]);
        foreach (array_keys(HelpData::QUERIES) as $key) {
            foreach ([$event, $empty] as $e) {
                $this->assertNotSame('', app(HelpData::class)->answer($admin, [$key], $e)['text'], $key);
            }
            if (HelpData::QUERIES[$key][3]) {
                foreach (HelpData::QUERIES[$key][1] as $role) {
                    $this->assertArrayHasKey(HelpData::QUERIES[$key][3], HelpAssistant::screensFor($role), "{$key} / {$role}");
                }
            }
        }
        $this->assertStringContainsString('Celíaco: **1**', app(HelpData::class)->answer($admin, ['dietary'], $event)['text']);
        $this->assertStringContainsString('faltan 30 días', app(HelpData::class)->answer($admin, ['event_info'], $event)['text']);
        $this->assertStringContainsString('**97** lugares libres', app(HelpData::class)->answer($admin, ['quota'], $event)['text']);
    }

    public function test_each_one_only_asks_about_its_own_events(): void
    {
        $event = $this->eventOf(User::factory()->create(['role' => 'planner', 'is_active' => true]));
        $other = $this->signIn('planner');
        $this->aiPicks(['guest_status']);
        $this->postJson('/api/help/ask', ['question' => 'x', 'event_id' => $event->id])->assertForbidden();
        Http::assertNothingSent();
        $this->assertStringContainsString('elegí primero un evento', $this->postJson('/api/help/ask', ['question' => 'x'])->assertOk()['answer']);
        $this->assertStringNotContainsString('Ana y Luis', app(HelpData::class)->answer($other, ['my_events'], $event)['text']);

        $hostess = $this->signIn('hostess');
        $this->postJson('/api/help/ask', ['question' => 'x', 'event_id' => $event->id])->assertForbidden();
        $hostess->hostessEvents()->attach($event->id);
        $this->postJson('/api/help/ask', ['question' => 'x', 'event_id' => $event->id])->assertOk()->assertJson(['kind' => 'data']);
        $this->aiPicks(['messages', 'quota']);
        $this->postJson('/api/help/ask', ['question' => 'x', 'event_id' => $event->id])->assertOk()->assertJson(['kind' => 'needs_data']);
    }

    public function test_casita_is_only_for_the_admin(): void
    {
        foreach ([['Carla Díaz', '2026-05-10', 1000000, 400000], ['Otro Cliente', '2026-06-10', 500000, 500000]] as [$client, $date, $total, $paid]) {
            $e = CasitaEvent::create(['client_name' => $client, 'event_date' => $date, 'menu' => 'Menú 1']);
            $e->items()->create(['description' => 'Menú 1', 'unit_price' => $total, 'quantity' => 1, 'total' => $total]);
            $e->payments()->create(['paid_on' => $date, 'kind' => 'pago', 'amount' => $paid]);
        }
        $this->travelTo('2026-07-01 12:00');
        foreach (['planner', 'hostess'] as $role) {
            $this->signIn($role);
            $this->aiPicks(['casita_summary', 'casita_income', 'casita_events', 'casita_debts', 'pending_admin']);
            $res = $this->postJson('/api/help/ask', ['question' => 'x'])->assertOk()->assertJson(['kind' => 'needs_data', 'screen' => null]);
            $this->assertStringNotContainsString('₲', $res['answer']);
            Http::assertSent(fn ($r) => !str_contains(json_encode($r->data()), 'casita_'));
        }
        $this->signIn('admin');
        $this->aiPicks(['casita_summary', 'casita_income', 'casita_debts'], '2026-05-01', '2026-05-31');
        $res = $this->postJson('/api/help/ask', ['question' => '¿Cuánto se facturó en mayo?'])->assertOk()->assertJson(['kind' => 'data', 'screen' => ['id' => 'casita_dashboard']]);
        $this->assertStringContainsString('del 01/05/2026 al 31/05/2026 (por fecha del evento): **1** evento.', $res['answer']);
        $this->assertStringContainsString('Facturado: **₲ 1.000.000**', $res['answer']);
        $this->assertStringContainsString('entraron **₲ 400.000**', $res['answer']);
        $this->assertStringContainsString("- 10/05/2026 · Carla Díaz · ₲ 600.000", $res['answer']);
        $this->assertStringNotContainsString('Otro Cliente', $res['answer']);

        // A made-up or reversed period doesn't break it
        $this->aiPicks(['casita_events'], '2026-06-30', '2026-05-01');
        $this->assertStringContainsString('**2** eventos', $this->postJson('/api/help/ask', ['question' => 'x'])->assertOk()['answer']);
        $this->aiPicks(['casita_events'], 'mayo', '2026-13-40');
        $this->assertStringContainsString('próximos: **0** eventos', $this->postJson('/api/help/ask', ['question' => 'x'])->assertOk()['answer']);
    }
}
