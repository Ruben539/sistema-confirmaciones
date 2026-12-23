<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Picks the WhatsApp (Meta) template for each action by itself: reads the account's templates from Meta and,
 * for each action, takes the first candidate (by name, in order) that is approved and has what the system
 * sends (variables, image header, quick-reply buttons). Language and named / numbered variables come from
 * Meta too, so nothing has to be declared in the .env. WHATSAPP_TPL_<ACTION> in the .env is only an
 * override: tried first, and skipped if it doesn't exist or doesn't fit.
 */
class WhatsAppTemplates
{
    /**
     * vars: what the system sends, in order (the names when the template uses named variables;
     * otherwise {{1}}, {{2}}... in this order). image: image header. buttons: quick-reply buttons.
     * candidates: template names in order of preference (* = any ending).
     */
    public const ACTIONS = [
        // "¡Hola {{1}}! 💌 {{2}} / Lugar: {{3}} / Lugares reservados: {{4}}" with "Sí" / "No" buttons.
        // {{2}} = "<hosts> te invitan a su celebración el <date> ✨"
        'invitation' => [
            'label' => 'Invitación',
            'vars' => ['nombre', 'invitacion', 'lugar', 'lugares'], 'image' => false, 'buttons' => 2,
            'candidates' => ['invitacion_evento*'],
        ],
        // Event's cover photo + details, "Sí, voy" / "No voy a poder" (events with a photo, confirmed by the bot)
        'invitation_image' => [
            'label' => 'Invitación con foto',
            'vars' => ['nombre', 'anfitriones', 'fecha', 'lugar', 'lugares'], 'image' => true, 'buttons' => 2,
            'candidates' => ['invitacion_imagen*'], 'optional' => true,
        ],
        // Events with a digital invitation: a "Visitar sitio web" button to the guest's own page
        // ({APP_URL}/confirmar/{{1}}, the {{1}} being the guest's token)
        'invitation_link' => [
            'label' => 'Invitación digital (link)',
            // image 'optional': with or without an image header (the event's flyer goes there)
            'vars' => ['nombre', 'anfitriones'], 'image' => 'optional', 'buttons' => 0, 'url_button' => true,
            'candidates' => ['invitacion_digital*'], 'optional' => true,
        ],
        'reminder' => [
            'label' => 'Recordatorio',
            'vars' => ['nombre', 'anfitriones', 'fecha_limite'], 'image' => false, 'buttons' => 2,
            'candidates' => ['recordatorio_evento*'],
        ],
        // Entry pass with the QR as image, outside the 24 h window
        'pass' => [
            'label' => 'Pase QR (confirmación)',
            'vars' => ['nombre', 'anfitriones', 'personas'], 'image' => true, 'buttons' => 0,
            'candidates' => ['confirmacion_qr*', 'confirmacion_asistenc*', 'pase_ingreso*'],
        ],
        // Any free text outside the 24 h window
        'notice' => [
            'label' => 'Aviso',
            'vars' => ['nombre', 'mensaje'], 'image' => false, 'buttons' => 0,
            'candidates' => ['aviso_mensaje*'],
        ],
    ];

    private const CACHE_KEY = 'wa:templates';
    private const BACKUP_KEY = 'wa:templates:last_ok';

    /**
     * Template to use for an action: ['name', 'language', 'named'], or null if the account has none that fits.
     */
    public static function resolve(string $action): ?array
    {
        $spec = self::ACTIONS[$action] ?? null;
        if (!$spec) {
            return null;
        }
        $override = trim((string) config("whatsapp.cloud.templates.{$action}"));
        $templates = self::all();

        // Meta couldn't be asked (and nothing remembered): the override or the first plain candidate, as before
        if ($templates === null) {
            $name = $override !== '' ? $override : collect($spec['candidates'])->first(fn ($c) => !str_contains($c, '*'));
            if (!$name) {
                return null;
            }
            [$name, $language] = array_pad(explode(':', $name, 2), 2, null);
            return ['name' => $name, 'language' => $language ?: config('whatsapp.cloud.language', 'es'), 'named' => false,
                'url_index' => !empty($spec['url_button']) ? 0 : null, 'image' => $spec['image'] === true];
        }

        $patterns = $override !== '' ? array_merge([explode(':', $override, 2)[0]], $spec['candidates']) : $spec['candidates'];
        $preferred = config('whatsapp.cloud.language', 'es');
        foreach ($patterns as $pattern) {
            $matches = collect($templates)
                ->filter(fn ($t) => Str::is($pattern, $t['name'] ?? '') && ($t['status'] ?? '') === 'APPROVED')
                ->filter(fn ($t) => self::problems($t, $spec) === [])
                // Same name in several languages: Spanish / the configured one first
                ->sortBy(fn ($t) => in_array($t['language'], [$preferred, 'es', 'es_AR', 'es_ES'], true) ? 0 : 1);
            if ($tpl = $matches->first()) {
                return [
                    'name' => $tpl['name'],
                    'language' => $tpl['language'],
                    'named' => self::isNamed($tpl),
                    // Position of the "Visitar sitio web" button with a variable link (the guest's token goes there)
                    'url_index' => self::dynamicUrlIndex($tpl),
                    // Image header: the send needs an image (the event's flyer / the QR)
                    'image' => (collect($tpl['components'] ?? [])->firstWhere('type', 'HEADER')['format'] ?? null) === 'IMAGE',
                ];
            }
        }
        return null;
    }

    /**
     * The text a guest receives with an action's template (for previews): body with the values in place and the
     * labels of its buttons. null if there is no template for it. Values by name, in the order the system sends.
     */
    public static function render(string $action, array $params): ?array
    {
        $resolved = self::resolve($action);
        $tpl = $resolved ? collect(self::all() ?? [])->first(fn ($t) => $t['name'] === $resolved['name'] && $t['language'] === $resolved['language']) : null;
        if (!$tpl) {
            return null;
        }
        $components = collect($tpl['components'] ?? []);
        $values = array_values($params);
        $fill = function (string $text) use ($params, $values) {
            return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/', function ($m) use ($params, $values) {
                return ctype_digit($m[1]) ? (string) ($values[(int) $m[1] - 1] ?? '') : (string) ($params[$m[1]] ?? '');
            }, $text);
        };
        $header = $components->firstWhere('type', 'HEADER');
        $footer = $components->firstWhere('type', 'FOOTER');

        return [
            'name' => $tpl['name'],
            'text' => trim(
                (($header['format'] ?? '') === 'TEXT' ? '*' . $fill((string) $header['text']) . "*\n\n" : '')
                . $fill((string) ($components->firstWhere('type', 'BODY')['text'] ?? ''))
                . ($footer ? "\n\n_" . $footer['text'] . '_' : '')
            ),
            'buttons' => collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? [])->pluck('text')->values()->all(),
        ];
    }

    /**
     * What doesn't fit in a template for an action (empty = it fits): variables, image header, buttons.
     */
    public static function problems(array $tpl, array $spec): array
    {
        $components = collect($tpl['components'] ?? []);
        $vars = self::variables($tpl);
        $problems = [];

        if (self::isNamed($tpl)) {
            if (array_diff($spec['vars'], $vars) || array_diff($vars, $spec['vars'])) {
                $problems[] = 'Variables {{' . implode('}}, {{', $vars) . '}}, deben ser {{' . implode('}}, {{', $spec['vars']) . '}}';
            }
        } elseif (count($vars) !== count($spec['vars'])) {
            $problems[] = count($vars) . ' variable(s), el sistema envía ' . count($spec['vars']) . ' (' . implode(', ', $spec['vars']) . ')';
        }

        $header = $components->firstWhere('type', 'HEADER');
        $hasImage = ($header['format'] ?? null) === 'IMAGE';
        if ($spec['image'] === 'optional') {
            if ($header && !$hasImage && (($header['format'] ?? 'TEXT') !== 'TEXT' || preg_match('/\{\{/', (string) ($header['text'] ?? '')))) {
                $problems[] = 'Tiene encabezado ' . ($header['format'] ?? '') . ' que el sistema no completa';
            }
        } elseif ($spec['image'] && !$hasImage) {
            $problems[] = 'Falta el encabezado de imagen';
        } elseif (!$spec['image'] && $header && ($header['format'] ?? 'TEXT') !== 'TEXT') {
            $problems[] = 'Tiene encabezado ' . $header['format'] . ' que el sistema no completa';
        } elseif (!$spec['image'] && $header && preg_match('/\{\{/', (string) ($header['text'] ?? ''))) {
            $problems[] = 'El encabezado tiene variables que el sistema no completa';
        }

        $buttons = collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? []);
        $quick = $buttons->where('type', 'QUICK_REPLY')->count();
        if ($quick !== $spec['buttons']) {
            $problems[] = "{$quick} botón(es) de respuesta rápida, el sistema usa {$spec['buttons']}";
        }
        $dynamicUrl = self::dynamicUrlIndex($tpl);
        if (!empty($spec['url_button'])) {
            $expectedUrl = rtrim(config('app.url'), '/') . '/confirmar/{{1}}';
            if ($dynamicUrl === null) {
                $problems[] = "Falta el botón \"Visitar sitio web\" con URL dinámica {$expectedUrl}";
            } elseif (!str_ends_with((string) ($buttons[$dynamicUrl]['url'] ?? ''), '/confirmar/{{1}}')) {
                $problems[] = "La URL del botón es {$buttons[$dynamicUrl]['url']}, debe ser {$expectedUrl}";
            }
        } elseif ($dynamicUrl !== null) {
            $problems[] = 'Tiene un botón de enlace con variable que el sistema no completa';
        }

        return $problems;
    }

    // Index (among the template's buttons) of the URL button whose link ends in a variable, or null
    public static function dynamicUrlIndex(array $tpl): ?int
    {
        $buttons = array_values(collect($tpl['components'] ?? [])->firstWhere('type', 'BUTTONS')['buttons'] ?? []);
        foreach ($buttons as $i => $b) {
            if (($b['type'] ?? '') === 'URL' && str_contains((string) ($b['url'] ?? ''), '{{')) {
                return $i;
            }
        }
        return null;
    }

    public static function isNamed(array $tpl): bool
    {
        if (isset($tpl['parameter_format'])) {
            return $tpl['parameter_format'] === 'NAMED';
        }
        $vars = self::variables($tpl);
        return $vars !== [] && !ctype_digit($vars[0]);
    }

    public static function variables(array $tpl): array
    {
        $body = (string) (collect($tpl['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? '');
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/', $body, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * The account's templates as Meta has them, remembered for 30 minutes (a template approved now is used
     * within that time). null when Meta can't be asked and there is no earlier list.
     */
    public static function all(bool $fresh = false): ?array
    {
        if (!$fresh && ($cached = Cache::get(self::CACHE_KEY)) !== null) {
            return $cached;
        }

        $cfg = config('whatsapp.cloud');
        if (empty($cfg['business_account_id']) || empty($cfg['token'])) {
            return null;
        }
        try {
            $res = Http::withToken($cfg['token'])->timeout(15)
                ->get("https://graph.facebook.com/{$cfg['graph_version']}/{$cfg['business_account_id']}/message_templates", [
                    'fields' => 'name,language,status,category,parameter_format,components',
                    'limit' => 250,
                ]);
            if ($res->successful()) {
                $list = $res->json('data', []);
                Cache::put(self::CACHE_KEY, $list, now()->addMinutes(30));
                Cache::forever(self::BACKUP_KEY, $list);
                return $list;
            }
            Log::warning('[WhatsApp Cloud] No se pudieron leer las plantillas: ' . $res->body());
        } catch (\Throwable $e) {
            Log::warning('[WhatsApp Cloud] No se pudieron leer las plantillas: ' . $e->getMessage());
        }

        // Meta down for a moment: the last list that was read, retried in 5 minutes
        $backup = Cache::get(self::BACKUP_KEY);
        if ($backup !== null) {
            Cache::put(self::CACHE_KEY, $backup, now()->addMinutes(5));
        }
        return $backup;
    }

    // After a template error from Meta (paused, deleted...): read the list again on the next send
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
