<?php

namespace Tests\Feature;

use App\Services\GoogleGeminiService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiInvitationDesignerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config()->set('services.gemini.api_key', 'test-gemini-key');
        config()->set('services.openai.api_key', 'test-openai-key');
        config()->set('services.openai.model', 'gpt-4o-mini');
        config()->set('services.openai.base_url', 'https://api.openai.com/v1');
    }

    public function test_uses_gemini_and_caches_identical_palette_requests(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'name' => 'Champán Nocturno',
                                'mode' => 'dark',
                                'primary_color' => '#D97706',
                                'secondary_color' => '#F59E0B',
                                'font_family' => 'serif',
                                'background_type' => 'gradient',
                                'background_value' => 'linear-gradient(145deg, #18181b 0%, #09090b 100%)',
                                'card_style' => 'glass',
                                'envelope_color' => '#831843',
                                'envelope_seal_color' => '#D97706',
                                'explanation' => 'Elegancia nocturna.',
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $service = new GoogleGeminiService();
        $first = $service->generateStylePalette('boda', 'Ana & Luis', 'dorado');
        $this->assertNotNull($first);
        $this->assertSame('Champán Nocturno', $first['name']);
        $this->assertSame('gemini', $service->lastProvider());

        // Second call with same inputs hits cache (zero new HTTP calls)
        $second = $service->generateStylePalette('boda', 'Ana & Luis', '  DORADO  ');
        $this->assertSame('Champán Nocturno', $second['name']);
        $this->assertSame('cache', $service->lastProvider());
        Http::assertSentCount(1);
    }

    public function test_falls_back_to_openai_and_opens_circuit_breaker_when_gemini_fails(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Quota exceeded']], 429),
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'welcome_message' => 'Bienvenidos a nuestra celebración.',
                            'dress_code_notes' => 'Elegante.',
                            'quote' => 'El amor todo lo puede.',
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        $service = new GoogleGeminiService();
        $copy = $service->generateInvitationCopy('boda', 'Ana & Luis', 'romantic');

        $this->assertNotNull($copy);
        $this->assertSame('Bienvenidos a nuestra celebración.', $copy['welcome_message']);
        $this->assertSame('openai', $service->lastProvider());
        // 1 Gemini call (429 stops trying other Gemini models immediately) + 1 OpenAI fallback call
        Http::assertSentCount(2);

        // Next different call skips Gemini completely due to circuit breaker -> goes straight to OpenAI
        $copy2 = $service->generateInvitationCopy('boda', 'Ana & Luis', 'formal');
        $this->assertNotNull($copy2);
        $this->assertSame('openai', $service->lastProvider());
        Http::assertSentCount(3);
    }
}
