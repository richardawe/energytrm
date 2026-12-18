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

    // ── Market Data ──────────────────────────────────────────────────────────
    'eia' => [
        'key' => env('EIA_API_KEY', ''),
    ],

    'fred' => [
        'key' => env('FRED_API_KEY', ''),
    ],

    // ── Public form protection ───────────────────────────────────────────────
    // Cloudflare Turnstile (free). Site key is public; the secret stays server-side.
    // With no secret set, the bot check is skipped (one warning is logged).
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY', ''),
        'secret_key' => env('TURNSTILE_SECRET_KEY', ''),
    ],

    // Site-wide cap on sends per public form per rolling hour (register, forgot password, trial).
    'form_guard' => [
        'hourly_cap' => (int) env('FORM_HOURLY_CAP', 30),
    ],

];
