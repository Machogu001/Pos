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
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'mobilesasa' => [
        'token' => env('SMS_API_TOKEN'),
        'sender_id' => env('SMS_SENDER_ID'),
        'base_url' => env('SMS_API_BASE_URL', 'https://api.mobilesasa.com/v1'),
    ],

    'business_central_pos_balance_sync' => env('BUSINESS_CENTRAL_POS_BALANCE_SYNC', false),
    'business_central_recover_held_sales' => env('BUSINESS_CENTRAL_RECOVER_HELD_SALES', false),

];
