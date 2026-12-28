<?php

namespace Tests\Feature;

use App\Models\HelpQuestion;
use App\Models\User;
use App\Services\HelpAssistant;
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
}
