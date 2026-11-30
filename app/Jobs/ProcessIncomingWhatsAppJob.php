<?php

namespace App\Jobs;

use App\Http\Controllers\RsvpController;
use App\Services\OpenAiWhatsAppService;
use App\Services\WhatsAppGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A guest's WhatsApp message received through the official Cloud API: the same conversation logic as with
 * the Baileys bot (RsvpController::handleIncomingWhatsApp), and its answer goes back through the API.
 * Supports burst debouncing (grouping rapid consecutive bubbles) and Whisper audio transcription.
 * Runs in the queue so Meta's webhook gets its 200 right away.
 */
class ProcessIncomingWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;
    public $timeout = 60;

    public function __construct(
        public string $phone,
        public string $text,
        public ?string $messageId = null,
        public ?string $mediaType = null,
        public ?string $mediaId = null,
        public ?string $batchToken = null
    ) {
    }

    public function handle(): void
    {
        $items = $this->collectItems();
        if (empty($items)) {
            return;
        }

        $textParts = [];
        $displayParts = [];
        $lastMediaType = null;
        $hadTranscribedAudio = false;
        $whisper = OpenAiWhatsAppService::audioTranscriptionEnabled() ? new OpenAiWhatsAppService() : null;

        foreach ($items as $item) {
            if (!empty($item['message_id'])) {
                WhatsAppGateway::markRead($item['message_id']);
            }

            $itemText = trim((string) ($item['text'] ?? ''));
            $itemMediaType = $item['media_type'] ?? null;
            $itemMediaId = $item['media_id'] ?? null;

            if ($itemMediaType) {
                $lastMediaType = $itemMediaType;
            }

            if ($itemText !== '') {
                $textParts[] = $itemText;
                $displayParts[] = $itemText;
            }

            if ($itemMediaType === 'audio' && $itemMediaId && $whisper) {
                $downloaded = WhatsAppGateway::downloadCloudMedia($itemMediaId);
                if ($downloaded) {
                    $transcript = $whisper->transcribeAudio(
                        $downloaded['bytes'],
                        'voice.' . $downloaded['ext'],
                        $downloaded['mime']
                    );
                    if ($transcript !== null && $transcript !== '') {
                        $textParts[] = $transcript;
                        $displayParts[] = "[Audio] {$transcript}";
                        $hadTranscribedAudio = true;
                    }
                }
            }
        }

        $combinedText = trim(implode("\n", $textParts));
        $storedDisplay = trim(implode("\n", $displayParts));

        if ($combinedText === '' && $lastMediaType === null) {
            return;
        }

        $payload = [
            'phone' => $this->phone,
            'message' => $combinedText,
            'channel' => 'cloud',
        ];
        if ($lastMediaType) {
            $payload['media_type'] = $lastMediaType;
        }
        if ($hadTranscribedAudio && $storedDisplay !== '') {
            $payload['display_message'] = $storedDisplay;
        }

        $request = Request::create('/api/rsvp/incoming-whatsapp', 'POST', $payload);
        // Internal call: the bot's shared secret (if any) does not apply here
        $request->headers->set('X-Webhook-Secret', (string) config('whatsapp.webhook_secret'));

        $response = app(RsvpController::class)->handleIncomingWhatsApp($request);
        $data = $response->getData(true);

        $reply = $data['reply'] ?? null;
        if (!$reply) {
            return;
        }

        $result = WhatsAppGateway::sendText($this->phone, $reply, $data['media_url'] ?? null, ['channel' => 'cloud']);
        if (!$result['ok']) {
            Log::warning("[WhatsApp Cloud] No se pudo responder a {$this->phone}: " . ($result['error'] ?? ''));
        }
    }

    /**
     * Returns the buffered burst items if this job is the latest debounced job for the phone,
     * an empty array if superseded by a newer message, or a single-item list for immediate jobs.
     */
    private function collectItems(): array
    {
        if ($this->batchToken === null) {
            return [[
                'text' => $this->text,
                'message_id' => $this->messageId,
                'media_type' => $this->mediaType,
                'media_id' => $this->mediaId,
            ]];
        }

        $pull = function (): array {
            $currentToken = Cache::get("wa:cloud_buf_token:{$this->phone}");
            if ($currentToken !== $this->batchToken) {
                // A newer message arrived while waiting: let the newer job flush the combined batch
                return [];
            }

            $items = Cache::pull("wa:cloud_buf:{$this->phone}", []);
            Cache::forget("wa:cloud_buf_token:{$this->phone}");
            return is_array($items) ? $items : [];
        };

        try {
            return Cache::lock("wa:cloud_buf_lock:{$this->phone}", 5)->block(3, $pull);
        } catch (\Throwable $e) {
            return $pull();
        }
    }
}
