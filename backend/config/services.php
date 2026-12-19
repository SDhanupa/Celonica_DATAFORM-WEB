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

    // NDI AI mapping suggestions. Without a key the feature reports itself as off; keyword suggestions still work.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL'),
        'model' => env('NDI_AI_MODEL', 'claude-opus-5-5'),
        'effort' => env('NDI_AI_EFFORT', 'medium'),
        'timeout' => (float) env('NDI_AI_TIMEOUT', 60),
        'cache_days' => (int) env('NDI_AI_CACHE_DAYS', 30),
    ],

    // NDI evidence encryption at rest (App\Services\Ndi\EvidenceVault). Generate with `php artisan ndi:data-key`.
    'ndi_data' => [
        'key' => env('NDI_DATA_KEY'),
        'previous_keys' => env('NDI_DATA_PREVIOUS_KEYS'),
    ],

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

    'textware' => [
        'api_url' => env('TEXTWARE_API_URL'),
        'username' => env('TEXTWARE_USERNAME'),
        'password' => env('TEXTWARE_PASSWORD'),
        'sender_id' => env('TEXTWARE_SENDER_ID'),
    ],

    // Backups written by the scheduler (php artisan ndi:backup), and the address it checks every five minutes.
    'ndi_backup' => [
        'path' => env('NDI_BACKUP_PATH', storage_path('app/backups')),
        'keycloak' => ['host' => env('KC_DB_HOST', 'keycloak-db'), 'port' => env('KC_DB_PORT', 5432), 'database' => env('KC_DB_DATABASE', 'keycloak_db'), 'username' => env('KC_DB_USERNAME', 'keycloak_user'), 'password' => env('KC_DB_PASSWORD')],
    ],
    'ndi_health_url' => env('NDI_HEALTH_URL', 'http://frontend/api/ndi/health'),

    // CEYSTEM form builder (app.ceylonica.org): research forms published to the Resources & Research page.
    'form_builder' => [
        'url' => env('FORM_BUILDER_API_URL'),
        'key' => env('FORM_BUILDER_API_KEY'),
    ],

];
