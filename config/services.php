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

    'kkiapay' => [
        'public_key' => env('KKIAPAY_PUBLIC_KEY'),
        'private_key' => env('KKIAPAY_PRIVATE_KEY'),
        'secret' => env('KKIAPAY_SECRET'),
        'sandbox' => env('KKIAPAY_SANDBOX', true),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'test_mode' => env('STRIPE_TEST_MODE', true),
    ],

    'lomi' => [
        // Clé secrète : lomi_sk_test_… (sandbox) ou lomi_sk_live_… (production).
        'secret_key' => env('LOMI_SECRET_KEY'),
        // Optionnel : force l'hôte API. Sinon déduit du préfixe de la clé.
        'base_url' => env('LOMI_BASE_URL'),
        // Devise facturée au client via lomi. (les prix KaMa sont en EUR).
        'currency' => env('LOMI_CURRENCY', 'XOF'),
    ],

   'elevenlabs' => [
        'api_key' => env('ELEVENLABS_API_KEY'),

        'voice_id' => env(
            'ELEVENLABS_VOICE_ID'
        ),

        'model' => env(
            'ELEVENLABS_MODEL',
            'eleven_v3'
        ),
    ],

];
