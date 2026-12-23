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

    /*
    |--------------------------------------------------------------------------
    | Social sign-in (Laravel Socialite)
    |--------------------------------------------------------------------------
    |
    | The redirect is a path on purpose: Socialite resolves it against the
    | application URL of whichever environment is running, so no environment
    | ever carries another one's callback. Register exactly these callbacks
    | with the provider — see docs/dev/social-login.md.
    |
    */

    // Cloudflare Turnstile on the sign-up forms and the contact form. Without both keys there is no
    // challenge. See docs/dev/auth-modal.md.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => '/auth/google/callback',
        // Google's own sign-in button and card (GoogleSignInButton) come from this script, loaded only where they are shown.
        'sign_in_script' => 'https://accounts.google.com/gsi/client',
        // The token exchange and profile fetch happen inside a web request:
        // a provider that hangs must not hold the worker for the whole
        // PHP execution limit.
        'guzzle' => ['connect_timeout' => 5, 'timeout' => 15],
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => '/auth/facebook/callback',
        'guzzle' => ['connect_timeout' => 5, 'timeout' => 15],
    ],

];
