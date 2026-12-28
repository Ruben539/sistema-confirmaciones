<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'spotify' => [
        'client_id' => env('SPOTIFY_CLIENT_ID', env('SPOTIFYCLIENTID')),
        'client_secret' => env('SPOTIFY_CLIENT_SECRET', env('SPOTIFYCLIENTSECRET')),
        'api_key' => env('SPOTIFY_API_KEY', env('SPOTIFYAPIKEY')),
    ],

    // Claude (Anthropic): "Asistente de listas" module, reads any guest-list Excel and proposes the invitations
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
    ],

    // OpenAI: conversational AI assistant for incoming WhatsApp RSVP messages
    'openai' => [
        'api_key' => env('OPEN_AI_API_KEY', env('OPENAI_API_KEY')),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'whisper_model' => env('OPENAI_WHISPER_MODEL', 'whisper-1'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        // Help chat of the panel: questions per user and day (each one has a cost)
        'help_daily_limit' => (int) env('HELP_DAILY_LIMIT', 50),
    ],

];
