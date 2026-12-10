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

    'textware' => [
        'api_url' => env('TEXTWARE_API_URL'),
        'username' => env('TEXTWARE_USERNAME'),
        'password' => env('TEXTWARE_PASSWORD'),
        'sender_id' => env('TEXTWARE_SENDER_ID'),
    ],

    // CEYSTEM form builder (app.ceylonica.org): research forms published to the Resources & Research page.
    'form_builder' => [
        'url' => env('FORM_BUILDER_API_URL'),
        'key' => env('FORM_BUILDER_API_KEY'),
    ],

];
