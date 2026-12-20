<?php

namespace App\Console\Commands;

use App\Services\WhatsAppGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Checks the WhatsApp Cloud API setup against Meta without sending anything (unless --send is given):
 * credentials format, token validity, phone number status, webhook subscription and that every
 * template configured in the .env exists in the configured language with what WhatsAppGateway sends.
 * Never prints the token or the app secret.
 */
class WhatsAppCheck extends Command
{
    protected $signature = 'whatsapp:check {--send= : Número (con código de país) al que enviar un aviso de prueba con la plantilla "notice"}';
    protected $description = 'Verifica la conexión con la API oficial de WhatsApp (Meta) y las plantillas configuradas';

    // What WhatsAppGateway sends for each template: body variables, quick-reply buttons, image header
    private const EXPECTED = [
        'invitation' => ['params' => 2, 'quick_replies' => 2, 'image_header' => false],
        'reminder' => ['params' => 3, 'quick_replies' => 2, 'image_header' => false],
        'pass' => ['params' => 3, 'quick_replies' => 0, 'image_header' => true],
        'notice' => ['params' => 2, 'quick_replies' => 0, 'image_header' => false],
    ];

    private int $errors = 0;

    public function handle(): int
    {
        $cfg = config('whatsapp.cloud');
        $base = "https://graph.facebook.com/{$cfg['graph_version']}";

        $this->info('1) Configuración del .env');
        $this->checkConfig($cfg);
        if (empty($cfg['token']) || empty($cfg['phone_number_id'])) {
            $this->error('Sin token o sin phone_number_id no se puede consultar a Meta.');
            return self::FAILURE;
        }
        $http = fn () => Http::withToken($cfg['token'])->timeout(20)->acceptJson();

        $this->newLine();
        $this->info('2) Token');
        $debug = $http()->get("$base/debug_token", ['input_token' => $cfg['token']]);
        if ($debug->failed()) {
            $this->fail_('Meta rechazó el token: ' . $this->metaError($debug));
            return self::FAILURE;
        }
        $d = $debug->json('data', []);
        if (!($d['is_valid'] ?? false)) {
            $this->fail_('Token inválido: ' . ($d['error']['message'] ?? 'sin detalle'));
            return self::FAILURE;
        }
        $expires = (int) ($d['expires_at'] ?? 0);
        $this->ok('Token válido (' . ($d['type'] ?? '?') . ')');
        $expires === 0
            ? $this->ok('No vence (permanente)')
            : $this->warn_('Vence el ' . date('Y-m-d H:i', $expires) . ' → usá un token permanente de usuario del sistema');
        foreach (['whatsapp_business_messaging', 'whatsapp_business_management'] as $scope) {
            in_array($scope, $d['scopes'] ?? [], true) ? $this->ok("Permiso $scope") : $this->fail_("Falta el permiso $scope");
        }

        $this->newLine();
        $this->info('3) Número');
        $phone = $http()->get("$base/{$cfg['phone_number_id']}", [
            'fields' => 'display_phone_number,verified_name,quality_rating,name_status,code_verification_status,platform_type,messaging_limit_tier,status',
        ]);
        if ($phone->failed()) {
            $this->fail_('No se pudo leer el número: ' . $this->metaError($phone));
        } else {
            $p = $phone->json();
            $this->ok(($p['display_phone_number'] ?? '?') . ' — ' . ($p['verified_name'] ?? '?'));
            $this->line('     Estado: ' . ($p['status'] ?? '?') . ' · Plataforma: ' . ($p['platform_type'] ?? '?') . ' · Nombre: ' . ($p['name_status'] ?? '?'));
            $quality = $p['quality_rating'] ?? '?';
            $quality === 'GREEN' ? $this->ok("Calidad: $quality") : $this->warn_("Calidad: $quality");
            $this->line('     Límite diario: ' . ($p['messaging_limit_tier'] ?? 'sin dato'));
            if (($p['platform_type'] ?? '') !== 'CLOUD_API') {
                $this->fail_('El número no está registrado en la Cloud API (platform_type debería ser CLOUD_API)');
            }
        }

        $waba = $cfg['business_account_id'] ?? null;
        $this->newLine();
        $this->info('4) Webhook');
        if (!$waba) {
            $this->warn_('Sin WHATSAPP_CLOUD_BUSINESS_ACCOUNT_ID: no se puede revisar el webhook ni las plantillas');
        } else {
            $subs = $http()->get("$base/$waba/subscribed_apps");
            if ($subs->failed()) {
                $this->fail_('No se pudo leer: ' . $this->metaError($subs));
            } elseif (empty($subs->json('data'))) {
                $this->fail_('Ninguna app suscripta a la cuenta: los mensajes entrantes no van a llegar');
            } else {
                foreach ($subs->json('data') as $app) {
                    $this->ok('App suscripta: ' . ($app['whatsapp_business_api_data']['name'] ?? $app['name'] ?? '?'));
                }
            }
            $this->line('     URL del webhook en Meta (debe ser esta): ' . rtrim(config('app.url'), '/') . '/api/whatsapp/webhook');

            $this->newLine();
            $this->info('5) Plantillas (idioma configurado: ' . $cfg['language'] . ')');
            $this->checkTemplates($http, $base, $waba, $cfg);
        }

        if ($to = $this->option('send')) {
            $this->newLine();
            $this->info("6) Envío de prueba a $to");
            $res = WhatsAppGateway::sendText($to, 'Prueba de conexión con la API oficial ✅', null, ['channel' => 'cloud', 'name' => 'Prueba', 'manual' => true]);
            ($res['ok'] ?? false) ? $this->ok('Meta aceptó el mensaje') : $this->fail_('Falló: ' . ($res['error'] ?? json_encode($res)));
        }

        $this->newLine();
        if ($this->errors) {
            $this->error("Hay {$this->errors} problema(s) para corregir.");
            return self::FAILURE;
        }
        $this->info('Todo en orden.');
        return self::SUCCESS;
    }

    private function checkConfig(array $cfg): void
    {
        ($cfg['enabled'] ?? false) ? $this->ok('WHATSAPP_CLOUD_ENABLED=true') : $this->fail_('WHATSAPP_CLOUD_ENABLED=false');
        foreach (['phone_number_id' => 'PHONE_NUMBER_ID', 'business_account_id' => 'BUSINESS_ACCOUNT_ID'] as $key => $env) {
            !empty($cfg[$key]) && ctype_digit((string) $cfg[$key]) ? $this->ok("$env cargado") : $this->fail_("WHATSAPP_CLOUD_$env vacío o con caracteres raros");
        }

        $token = (string) ($cfg['token'] ?? '');
        if ($token === '') {
            $this->fail_('WHATSAPP_CLOUD_TOKEN vacío');
        } elseif (!ctype_alnum($token)) {
            $this->fail_('WHATSAPP_CLOUD_TOKEN tiene caracteres que no son letras/números (¿quedó cortado con ">" o con espacios/comillas?)');
        } else {
            $this->ok('WHATSAPP_CLOUD_TOKEN cargado (' . strlen($token) . ' caracteres)');
        }

        $secret = (string) ($cfg['app_secret'] ?? '');
        if ($this->isHexSecret($secret)) {
            $this->ok('WHATSAPP_CLOUD_APP_SECRET con formato de clave secreta de app');
        } elseif (str_starts_with($secret, 'EAA')) {
            $this->fail_('WHATSAPP_CLOUD_APP_SECRET tiene un token de acceso, no la "Clave secreta de la app" (32 caracteres hex): el webhook rechazará todo con 401');
        } else {
            $this->fail_('WHATSAPP_CLOUD_APP_SECRET vacío o con formato incorrecto (debe ser 32 caracteres hex)');
        }

        !empty($cfg['verify_token']) ? $this->ok('WHATSAPP_CLOUD_VERIFY_TOKEN cargado') : $this->warn_('WHATSAPP_CLOUD_VERIFY_TOKEN vacío');
        $this->line('     WHATSAPP_DRIVER=' . config('whatsapp.driver') . ' · WHATSAPP_BAILEYS_DAILY_LIMIT=' . config('whatsapp.baileys_daily_limit'));
    }

    private function checkTemplates(\Closure $http, string $base, string $waba, array $cfg): void
    {
        $res = $http()->get("$base/$waba/message_templates", ['fields' => 'name,language,status,category,components', 'limit' => 200]);
        if ($res->failed()) {
            $this->fail_('No se pudieron leer las plantillas: ' . $this->metaError($res));
            return;
        }
        $all = collect($res->json('data', []));

        foreach (self::EXPECTED as $key => $expected) {
            $name = $cfg['templates'][$key] ?? null;
            $this->line("   • $key → " . ($name ?: '(sin configurar)'));
            if (!$name) {
                $this->fail_("WHATSAPP_TPL_" . strtoupper($key) . ' vacío', 5);
                continue;
            }
            $sameName = $all->where('name', $name);
            if ($sameName->isEmpty()) {
                $this->fail_("No existe en Meta. Disponibles: " . $all->pluck('name')->unique()->implode(', '), 5);
                continue;
            }
            $tpl = $sameName->firstWhere('language', $cfg['language']);
            if (!$tpl) {
                $this->fail_("Existe solo en idioma(s) " . $sameName->pluck('language')->implode(', ')
                    . " → poné WHATSAPP_CLOUD_TEMPLATE_LANGUAGE=" . $sameName->first()['language'], 5);
                $tpl = $sameName->first();
            }
            ($tpl['status'] ?? '') === 'APPROVED'
                ? $this->ok("Aprobada · {$tpl['category']} · {$tpl['language']}", 5)
                : $this->fail_('Estado: ' . ($tpl['status'] ?? '?'), 5);

            $components = collect($tpl['components'] ?? []);
            $body = (string) ($components->firstWhere('type', 'BODY')['text'] ?? '');
            preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body, $m);
            $params = count(array_unique($m[1]));
            $header = $components->firstWhere('type', 'HEADER');
            $hasImage = ($header['format'] ?? null) === 'IMAGE';
            $quick = collect($components->firstWhere('type', 'BUTTONS')['buttons'] ?? [])->where('type', 'QUICK_REPLY');

            $params === $expected['params']
                ? $this->ok("$params variable(s)", 5)
                : $this->fail_("Tiene $params variable(s), el sistema envía {$expected['params']}", 5);
            $hasImage === $expected['image_header']
                ? ($expected['image_header'] ? $this->ok('Encabezado de imagen', 5) : null)
                : $this->fail_($expected['image_header'] ? 'Falta el encabezado de tipo IMAGEN (para el QR)' : 'Tiene encabezado ' . ($header['format'] ?? '') . ' que el sistema no completa', 5);
            $quick->count() === $expected['quick_replies']
                ? ($expected['quick_replies'] ? $this->ok($quick->count() . ' botones: ' . $quick->pluck('text')->implode(' / '), 5) : null)
                : $this->fail_("Tiene {$quick->count()} botón(es) de respuesta rápida, el sistema envía {$expected['quick_replies']}", 5);
        }
    }

    private function isHexSecret(string $s): bool
    {
        return (bool) preg_match('/^[0-9a-f]{32}$/i', $s);
    }

    private function metaError($response): string
    {
        $e = $response->json('error', []);
        return ($e['message'] ?? $response->body()) . (isset($e['code']) ? " (código {$e['code']})" : '');
    }

    private function ok(string $msg, int $indent = 3): void
    {
        $this->line(str_repeat(' ', $indent) . "<fg=green>✔</> $msg");
    }

    private function warn_(string $msg, int $indent = 3): void
    {
        $this->line(str_repeat(' ', $indent) . "<fg=yellow>!</> $msg");
    }

    private function fail_(string $msg, int $indent = 3): void
    {
        $this->errors++;
        $this->line(str_repeat(' ', $indent) . "<fg=red>✘</> $msg");
    }
}
