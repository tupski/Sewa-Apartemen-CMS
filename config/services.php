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

    // IndexNow URL-change pings (Bing/Yandex/Naver/...; not Google).
    // Blank key = feature fully off: no pings, no key file served.
    // Generate a key with: openssl rand -hex 16
    'indexnow' => [
        'key' => env('INDEXNOW_KEY', ''),
        'endpoint' => env('INDEXNOW_ENDPOINT', 'https://api.indexnow.org/indexnow'),
    ],

    'geoapify' => [
        'key' => env('GEOAPIFY_API_KEY', ''),
        // SEC-003: NO fallback to GEOAPIFY_API_KEY — the map key is rendered
        // into the browser, so it must be a separate, referrer-restricted key.
        // Blank = Geoapify tiles disabled, map falls back to OSM standard tiles.
        'map_key' => env('GEOAPIFY_MAP_KEY', ''),
        'radius' => env('GEOAPIFY_RADIUS', 2000),
        'max_results' => env('GEOAPIFY_MAX_RESULTS', 20),
    ],

];
