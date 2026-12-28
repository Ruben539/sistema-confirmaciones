<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Generates invitation visual palettes, welcome/dress-code copy, and dedication suggestions.
 * Uses Google Gemini first (only valid Flash models) and falls back automatically to OpenAI
 * when Gemini is unconfigured, rate-limited, or unavailable. Includes a short circuit-breaker
 * and result caching to avoid hammering external AI APIs.
 */
class GoogleGeminiService
{
    protected ?string $apiKey;
    protected ?string $openAiKey;
    protected string $openAiModel;
    protected string $openAiBaseUrl;

    protected ?string $lastProvider = null;

    // Valid, fast, low-cost Gemini models in priority order
    protected array $fallbackModels = [
        'gemini-2.5-flash',
        'gemini-2.0-flash',
        'gemini-flash-latest',
    ];

    private const GEMINI_COOLDOWN_KEY = 'ai:gemini:cooldown';
    private const GEMINI_COOLDOWN_SECONDS = 600; // 10 min circuit breaker on auth/quota/outage
    private const CACHE_TTL_SECONDS = 1800; // 30 min cache for identical inputs

    public function __construct()
    {
        $this->apiKey = config('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        $this->openAiKey = config('services.openai.api_key') ?: env('OPEN_AI_API_KEY') ?: env('OPENAI_API_KEY');
        $this->openAiModel = (string) (config('services.openai.model') ?: 'gpt-4o-mini');
        $this->openAiBaseUrl = rtrim((string) (config('services.openai.base_url') ?: 'https://api.openai.com/v1'), '/');
    }

    /**
     * True when at least one AI provider (Gemini or OpenAI) is configured.
     */
    public static function isConfigured(): bool
    {
        $gemini = config('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        $openai = config('services.openai.api_key') ?: env('OPEN_AI_API_KEY') ?: env('OPENAI_API_KEY');

        return !empty($gemini) || !empty($openai);
    }

    public function lastProvider(): ?string
    {
        return $this->lastProvider;
    }

    /**
     * Generate raw text (or JSON) with Gemini first, falling back to OpenAI on failure.
     */
    public function generateContent(
        string $prompt,
        ?string $systemInstruction = null,
        bool $expectJson = false,
        int $maxTokens = 500
    ): ?string {
        $this->lastProvider = null;

        // 1. Try Google Gemini (unless temporarily in cooldown due to quota/auth/outage)
        if ($this->apiKey && !Cache::has(self::GEMINI_COOLDOWN_KEY)) {
            $geminiText = $this->callGemini($prompt, $systemInstruction, $expectJson, $maxTokens);
            if ($geminiText !== null) {
                $this->lastProvider = 'gemini';
                return $geminiText;
            }
        }

        // 2. Automatic fallback to OpenAI
        if ($this->openAiKey) {
            $openAiText = $this->callOpenAi($prompt, $systemInstruction, $expectJson, $maxTokens);
            if ($openAiText !== null) {
                $this->lastProvider = 'openai';
                return $openAiText;
            }
        }

        if (!$this->apiKey && !$this->openAiKey) {
            Log::warning('Neither Gemini nor OpenAI API key is configured.');
        }

        return null;
    }

    protected function callGemini(string $prompt, ?string $systemInstruction, bool $expectJson, int $maxTokens): ?string
    {
        $hardFailureCount = 0;

        foreach ($this->fallbackModels as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($this->apiKey);

            $generationConfig = [
                'temperature' => 0.7,
                'maxOutputTokens' => $maxTokens,
            ];
            if ($expectJson) {
                $generationConfig['responseMimeType'] = 'application/json';
            }

            $payload = [
                'contents' => [
                    ['parts' => [['text' => $prompt]]],
                ],
                'generationConfig' => $generationConfig,
            ];

            if ($systemInstruction) {
                $payload['systemInstruction'] = [
                    'parts' => [['text' => $systemInstruction]],
                ];
            }

            try {
                $response = Http::timeout(18)->acceptJson()->post($url, $payload);
                $status = $response->status();

                if ($response->successful()) {
                    $text = $response->json('candidates.0.content.parts.0.text');
                    if (is_string($text) && trim($text) !== '') {
                        return trim($text);
                    }
                } else {
                    Log::warning("Gemini model {$model} returned HTTP {$status}: " . mb_substr($response->body(), 0, 200));

                    // Invalid key / billing / quota exceeded: stop trying more Gemini models and open circuit breaker
                    if (in_array($status, [401, 403, 429], true)) {
                        Cache::put(self::GEMINI_COOLDOWN_KEY, $status, now()->addSeconds(self::GEMINI_COOLDOWN_SECONDS));
                        return null;
                    }
                    if ($status >= 500) {
                        $hardFailureCount++;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Gemini model {$model} exception: " . $e->getMessage());
                $hardFailureCount++;
            }
        }

        if ($hardFailureCount >= count($this->fallbackModels)) {
            Cache::put(self::GEMINI_COOLDOWN_KEY, 'outage', now()->addSeconds(self::GEMINI_COOLDOWN_SECONDS));
        }

        return null;
    }

    protected function callOpenAi(string $prompt, ?string $systemInstruction, bool $expectJson, int $maxTokens): ?string
    {
        $messages = [];
        if ($systemInstruction) {
            $messages[] = ['role' => 'system', 'content' => $systemInstruction];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $payload = [
            'model' => $this->openAiModel,
            'messages' => $messages,
            'temperature' => 0.7,
            'max_tokens' => $maxTokens,
        ];
        if ($expectJson) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        try {
            $response = Http::timeout(20)
                ->withToken($this->openAiKey)
                ->acceptJson()
                ->post("{$this->openAiBaseUrl}/chat/completions", $payload);

            if ($response->successful()) {
                $text = $response->json('choices.0.message.content');
                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }
            } else {
                Log::warning("OpenAI fallback ({$this->openAiModel}) returned HTTP {$response->status()}: " . mb_substr($response->body(), 0, 200));
            }
        } catch (\Throwable $e) {
            Log::warning('OpenAI fallback exception: ' . $e->getMessage());
        }

        return null;
    }

    protected function decodeJson(?string $raw): ?array
    {
        if (!$raw) {
            return null;
        }

        $cleaned = trim($raw);
        $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned);
        $cleaned = preg_replace('/\s*```$/i', '', $cleaned);

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{[\s\S]*\}/', $cleaned, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Generate a personalized color palette & style configuration for an event.
     * Cached 30 min per (eventType, coupleNames, vibe) unless $fresh = true.
     */
    public function generateStylePalette(string $eventType, string $coupleNames, ?string $preferredVibe = null, bool $fresh = false): ?array
    {
        $normVibe = mb_strtolower(trim((string) $preferredVibe));
        $cacheKey = 'ai:palette:' . sha1(mb_strtolower(trim($eventType)) . '|' . mb_strtolower(trim($coupleNames)) . '|' . $normVibe);

        if (!$fresh && ($cached = Cache::get($cacheKey))) {
            $this->lastProvider = 'cache';
            return $cached;
        }

        $vibeContext = $preferredVibe ? " con vibra o preferencia: {$preferredVibe}" : '';
        $prompt = <<<EOT
Eres un diseñador de invitaciones digitales de alta gama.
Crea una paleta de colores y configuración visual armoniosa para un evento tipo: "{$eventType}", organizado por: "{$coupleNames}"{$vibeContext}.

Responde ÚNICAMENTE con un objeto JSON válido con esta estructura:
{
  "name": "Nombre descriptivo y elegante del estilo (ej: Champán & Terciopelo)",
  "mode": "dark",
  "primary_color": "#D97706",
  "secondary_color": "#F59E0B",
  "font_family": "serif",
  "background_type": "gradient",
  "background_value": "linear-gradient(145deg, #18181b 0%, #09090b 100%)",
  "card_style": "glass",
  "envelope_color": "#831843",
  "envelope_seal_color": "#D97706",
  "explanation": "Frase de 1 línea explicando por qué esta combinación realza la elegancia del evento."
}

Valores permitidos:
- mode: "dark" o "light"
- font_family: "serif" o "sans" o "script"
- background_type: "gradient" o "solid"
- card_style: "glass" o "solid"
- Colores en formato hexadecimal (#RRGGBB).
EOT;

        $decoded = $this->decodeJson($this->generateContent($prompt, 'Responde estrictamente con JSON puro, sin markdown.', true, 450));
        if ($decoded) {
            Cache::put($cacheKey, $decoded, now()->addSeconds(self::CACHE_TTL_SECONDS));
        }

        return $decoded;
    }

    /**
     * Generate invitation welcome copy, quote, and dress code notes.
     * Cached 30 min per (eventType, coupleNames, tone) unless $fresh = true.
     */
    public function generateInvitationCopy(string $eventType, string $coupleNames, string $tone = 'romantic', bool $fresh = false): ?array
    {
        $cacheKey = 'ai:copy:' . sha1(mb_strtolower(trim($eventType)) . '|' . mb_strtolower(trim($coupleNames)) . '|' . mb_strtolower(trim($tone)));

        if (!$fresh && ($cached = Cache::get($cacheKey))) {
            $this->lastProvider = 'cache';
            return $cached;
        }

        $prompt = <<<EOT
Eres un redactor profesional de invitaciones de eventos y bodas de lujo.
Redacta textos emotivos para el evento de: "{$coupleNames}" (tipo de evento: {$eventType}), con tono: {$tone}.

Responde ÚNICAMENTE con un JSON válido con esta estructura exacta:
{
  "welcome_message": "Texto emotivo de bienvenida de 2 párrafos cortos para la tarjeta inicial de la invitación web.",
  "dress_code_notes": "Consejo de etiqueta cálido y elegante para orientar a los invitados sobre su vestimenta (ej: colores reservados, calzado cómodo si hay césped, etc.).",
  "quote": "Una frase inspiradora corta o cita poética sobre el amor, la celebración o la compañía."
}
EOT;

        $decoded = $this->decodeJson($this->generateContent($prompt, 'Responde estrictamente con JSON puro, sin markdown.', true, 450));
        if ($decoded) {
            Cache::put($cacheKey, $decoded, now()->addSeconds(self::CACHE_TTL_SECONDS));
        }

        return $decoded;
    }

    /**
     * Suggest a warm dedication message for a guest to send in their RSVP.
     */
    public function suggestDedication(string $guestName, string $coupleNames, string $eventType = 'boda', string $tone = 'cariñoso'): ?string
    {
        $prompt = "Eres un invitado llamado {$guestName} escribiendo una dedicatoria breve (máximo 2 oraciones, tono {$tone}, en español rioplatense/paraguayo natural) para {$coupleNames} en su {$eventType}. Responde solo el texto de la dedicatoria, sin comillas.";

        return $this->generateContent($prompt, 'Responde únicamente con el texto breve de la dedicatoria.', false, 180);
    }
}
