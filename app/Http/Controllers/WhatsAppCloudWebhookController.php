<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessIncomingWhatsAppJob;
use App\Services\WhatsAppGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Webhook of the official WhatsApp Cloud API (Meta): verification when it's configured (GET) and the
 * guests' messages (POST), signed with the app secret.
 */
class WhatsAppCloudWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $token = config('whatsapp.cloud.verify_token');
        if ($token && $request->query('hub_mode') === 'subscribe' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }
        return response('Forbidden', 403);
    }

    public function receive(Request $request)
    {
        $secret = config('whatsapp.cloud.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        if (!$secret || !hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response('Invalid signature', 401);
        }

        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];

                foreach ($value['messages'] ?? [] as $message) {
                    $this->handleMessage($message);
                }

                // Delivery problems of what we sent (number without WhatsApp, template rejected...)
                foreach ($value['statuses'] ?? [] as $status) {
                    if (($status['status'] ?? null) === 'failed') {
                        $error = $status['errors'][0] ?? [];
                        Log::warning('[WhatsApp Cloud] Mensaje no entregado a ' . ($status['recipient_id'] ?? '?') . ': '
                            . ($error['code'] ?? '') . ' ' . ($error['error_data']['details'] ?? $error['title'] ?? ''));
                    }
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    private function handleMessage(array $message): void
    {
        $id = $message['id'] ?? null;
        // Meta may deliver the same message twice
        if ($id && !Cache::add("wa:msg:{$id}", true, now()->addDay())) {
            return;
        }

        $phone = preg_replace('/[^\d]/', '', (string) ($message['from'] ?? ''));
        if ($phone === '') {
            return;
        }
        WhatsAppGateway::markInbound($phone);

        $type = $message['type'] ?? '';
        $text = match ($type) {
            'text' => $message['text']['body'] ?? '',
            // Template quick reply buttons: "Ver invitación", "1" (Sí, voy) / "2" (No voy a poder)
            'button' => ($message['button']['payload'] ?? null) === WhatsAppGateway::VIEW_INVITATION
                ? 'Ver invitación'
                : ($message['button']['payload'] ?? $message['button']['text'] ?? ''),
            'interactive' => $message['interactive']['button_reply']['id']
                ?? $message['interactive']['list_reply']['id']
                ?? $message['interactive']['button_reply']['title'] ?? '',
            'reaction' => '',
            // Photos / videos / documents: caption counts as text
            'image', 'video', 'document' => $message[$type]['caption'] ?? '',
            default => '',
        };

        $mediaType = match ($type) {
            'audio' => 'audio',
            'image' => 'imagen',
            'video' => 'video',
            'document' => 'documento',
            'sticker' => 'sticker',
            'location' => 'ubicacion',
            'contacts' => 'contacto',
            default => null,
        };

        $mediaId = $type === 'audio' ? ($message['audio']['id'] ?? null) : null;
        $trimmed = trim($text);

        if ($trimmed === '' && $mediaType === null) {
            return;
        }

        $debounceSeconds = max(0, (int) config('whatsapp.debounce_seconds', 5));
        $isQuickButton = in_array($type, ['button', 'interactive'], true)
            || in_array(mb_strtolower($trimmed), ['1', '1️⃣', '2', '2️⃣', 'ver invitacion', 'ver invitación'], true);

        // Quick-reply taps without a pending burst go straight through with zero delay
        if ($debounceSeconds === 0 || ($isQuickButton && !Cache::has("wa:cloud_buf:{$phone}"))) {
            ProcessIncomingWhatsAppJob::dispatch($phone, $trimmed, $id, $mediaType, $mediaId);
            return;
        }

        // Group rapid consecutive messages from the same guest into one batch before replying
        $batchToken = (string) Str::uuid();
        $append = function () use ($phone, $trimmed, $id, $mediaType, $mediaId, $batchToken): void {
            $items = Cache::get("wa:cloud_buf:{$phone}", []);
            if (!is_array($items)) {
                $items = [];
            }
            $items[] = [
                'text' => $trimmed,
                'message_id' => $id,
                'media_type' => $mediaType,
                'media_id' => $mediaId,
            ];
            Cache::put("wa:cloud_buf:{$phone}", array_slice($items, -15), now()->addMinutes(5));
            Cache::put("wa:cloud_buf_token:{$phone}", $batchToken, now()->addMinutes(5));
        };

        try {
            Cache::lock("wa:cloud_buf_lock:{$phone}", 5)->block(3, $append);
        } catch (\Throwable $e) {
            $append();
        }

        ProcessIncomingWhatsAppJob::dispatch($phone, '', $id, null, null, $batchToken)
            ->delay(now()->addSeconds($debounceSeconds));
    }
}
