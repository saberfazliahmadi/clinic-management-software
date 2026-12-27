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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'bale' => [
        'bot_token' => env('BALE_BOT_TOKEN'),
        'base_url' => env('BALE_BASE_URL', 'https://tapi.bale.ai'),
    ],

    // SMS. Without a sender, the standard line of the account is used
    'kavenegar' => [
        'api_key' => env('KAVENEGAR_API_KEY'),
        'sender' => env('KAVENEGAR_SENDER'),
        'base_url' => env('KAVENEGAR_BASE_URL', 'https://api.kavenegar.com'),
    ],

    // The AI service in the folder "ai-service". Every value of AI_ENABLED that is not a clear yes keeps it off
    'ai' => [
        'enabled' => filter_var(env('AI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'clinical_checks' => filter_var(env('AI_CLINICAL_CHECKS', false), FILTER_VALIDATE_BOOLEAN),
        'url' => env('AI_SERVICE_URL') ?: 'http://127.0.0.1:8100',
        'secret' => env('AI_SERVICE_SECRET'),
        'key_id' => env('AI_SERVICE_KEY_ID') ?: 'k1',
    ],

];
