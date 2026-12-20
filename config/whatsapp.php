<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Bot (Baileys)
    |--------------------------------------------------------------------------
    */

    'bot_url' => env('WHATSAPP_BOT_URL', 'http://127.0.0.1:3001/lead'),

    // Other Baileys bots (one per extra WhatsApp number), as "session=url" separated by commas, e.g.
    // WHATSAPP_BOT_SESSIONS=numero2=http://127.0.0.1:3002 . The session is the bot's BOT_SESSION. A guest who
    // writes to one of them is answered from the panel through that same bot; the rest go through bot_url.
    // When a bot is turned off, take it out of here: its guests go back to bot_url.
    'bot_sessions' => collect(explode(',', (string) env('WHATSAPP_BOT_SESSIONS', '')))
        ->map(fn ($pair) => array_map('trim', explode('=', $pair, 2)))
        ->filter(fn ($pair) => count($pair) === 2 && $pair[0] !== '' && $pair[1] !== '')
        ->mapWithKeys(fn ($pair) => [$pair[0] => rtrim(preg_replace('#/lead/?$#', '', $pair[1]), '/')])
        ->all(),

    /*
    |--------------------------------------------------------------------------
    | Sending channel: "baileys" (our Node bot) or "cloud" (official WhatsApp Cloud API by Meta)
    |--------------------------------------------------------------------------
    */

    'driver' => env('WHATSAPP_DRIVER', 'baileys'),

    // false = no automatic WhatsApp at all: the bot doesn't answer and nothing is sent by itself (invitations,
    // reminders, passes, corrections, notices). Only messages written by hand in the panel's "WhatsApp" module
    // go out; incoming messages are still saved so they can be read and answered there.
    'automation' => (bool) env('WHATSAPP_AUTOMATION_ENABLED', true),

    // true = use OpenAI (OPEN_AI_API_KEY) to understand natural WhatsApp messages and craft warm replies,
    // with automatic fallback to the built-in rules if OpenAI is unconfigured or times out.
    'ai_enabled' => (bool) env('WHATSAPP_AI_ENABLED', true),
    'ai_timeout' => (int) env('WHATSAPP_AI_TIMEOUT', 10),

    // Transcribe incoming voice notes with OpenAI Whisper before deciding the RSVP response
    'audio_transcription' => (bool) env('WHATSAPP_AUDIO_TRANSCRIPTION', true),

    // Seconds to group rapid consecutive messages from the same guest into one before replying (Cloud API)
    'debounce_seconds' => (int) env('WHATSAPP_DEBOUNCE_SECONDS', 5),

    'cloud' => [
        // false = everything goes through the Baileys bot, even with the Cloud credentials loaded
        'enabled' => (bool) env('WHATSAPP_CLOUD_ENABLED', true),
        'graph_version' => env('WHATSAPP_CLOUD_GRAPH_VERSION', 'v26.0'),
        'phone_number_id' => env('WHATSAPP_CLOUD_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_CLOUD_BUSINESS_ACCOUNT_ID'),
        'token' => env('WHATSAPP_CLOUD_TOKEN'),
        // Signs every webhook call from Meta (X-Hub-Signature-256)
        'app_secret' => env('WHATSAPP_CLOUD_APP_SECRET'),
        // Word we choose; Meta sends it back once when the webhook is configured
        'verify_token' => env('WHATSAPP_CLOUD_VERIFY_TOKEN'),
        // Preferred language when a template exists in several (the language of each one comes from Meta)
        'language' => env('WHATSAPP_CLOUD_TEMPLATE_LANGUAGE', 'es'),

        // Message templates (needed to write first / after 24 h without the guest writing) are picked by
        // themselves from the ones approved in Meta: see App\Services\WhatsAppTemplates::ACTIONS. These are
        // only optional overrides (a template name, tried first; "name:code" if Meta can't be asked).
        'templates' => [
            'invitation' => env('WHATSAPP_TPL_INVITATION'),
            'invitation_image' => env('WHATSAPP_TPL_INVITATION_IMAGE'),
            'reminder' => env('WHATSAPP_TPL_REMINDER'),
            'pass' => env('WHATSAPP_TPL_PASS'),
            'notice' => env('WHATSAPP_TPL_NOTICE'),
        ],
    ],

    // Shared secret the bot sends in X-Webhook-Secret when forwarding incoming messages.
    // Without it anyone could post fake guest replies (or "APROBAR n") to the webhook.
    'webhook_secret' => env('WHATSAPP_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Anti-block throttling (per WhatsApp session / phone number)
    |--------------------------------------------------------------------------
    |
    | Baileys is not an official API: WhatsApp can ban numbers that send too
    | much too fast. These limits apply to every automated message sent from
    | the same session, no matter which screen or command triggered it.
    |
    */

    // Random pause between two messages of the Baileys bot, in seconds
    'min_delay' => (int) env('WHATSAPP_MIN_DELAY', 20),
    'max_delay' => (int) env('WHATSAPP_MAX_DELAY', 45),

    // After this many messages in a row, take a longer break (seconds)
    'burst_size' => (int) env('WHATSAPP_BURST_SIZE', 30),
    'burst_pause' => (int) env('WHATSAPP_BURST_PAUSE', 300),

    // Max automated messages per bot session per day
    'daily_limit' => (int) env('WHATSAPP_DAILY_LIMIT', 150),

    // Invitations / reminders (writing first, the riskiest for an unofficial number) the bot sends per day
    // in total. In "auto" events the rest go through the official API.
    'baileys_daily_limit' => (int) env('WHATSAPP_BAILEYS_DAILY_LIMIT', 30),

    // Official Cloud API: not banned for pacing, short gaps; Meta's daily limit of new contacts
    // (250 for a business not verified yet)
    'cloud_min_delay' => (int) env('WHATSAPP_CLOUD_MIN_DELAY', 1),
    'cloud_max_delay' => (int) env('WHATSAPP_CLOUD_MAX_DELAY', 3),
    'cloud_daily_limit' => (int) env('WHATSAPP_CLOUD_DAILY_LIMIT', 250),

];
