<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'umami' => [
        'website_id' => env('UMAMI_WEBSITE_ID'),

        /*
        | Base URL of the Umami instance: Umami Cloud, or your own self-hosted
        | Umami. The tracker is loaded from {url}/script.js.
        */
        'url' => env('UMAMI_URL', 'https://cloud.umami.is'),

        /*
        | Full tracker URL, for instances that serve it under another name
        | (Umami's TRACKER_SCRIPT_NAME). Takes precedence over the base URL.
        */
        'script_url' => env('UMAMI_SCRIPT_URL'),
    ],

    /*
    | The sign-ups endpoint Umami reads (GET /api/umami/signups): counts of
    | new accounts, behind a bearer token. No token, no answer.
    */
    'umami_signups' => [
        'token' => env('UMAMI_SIGNUPS_TOKEN'),
        'model' => env('UMAMI_SIGNUPS_MODEL', User::class),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
