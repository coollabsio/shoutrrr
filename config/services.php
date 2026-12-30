<?php

use App\Services\Publishing\Connectors\LinkedInConnector;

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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Any OpenID Connect provider, for social login only. `name` labels the button.
    'oidc' => [
        'name' => env('OIDC_NAME') ?: 'SSO',
        'issuer' => env('OIDC_ISSUER_URL'),
        'client_id' => env('OIDC_CLIENT_ID'),
        'client_secret' => env('OIDC_CLIENT_SECRET'),
        'redirect' => env('OIDC_REDIRECT_URI'),
    ],

    'x' => [
        'client_id' => env('X_CLIENT_ID'),
        'client_secret' => env('X_CLIENT_SECRET'),
        'redirect' => env('X_REDIRECT_URI'),
        'bearer_token' => env('X_BEARER_TOKEN'),
    ],

    'linkedin-openid' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'redirect' => env('LINKEDIN_REDIRECT_URI'),
        'api_version' => env('LINKEDIN_API_VERSION', LinkedInConnector::DEFAULT_VERSION),
    ],

    // LinkedIn Pages/Organizations run through a SEPARATE developer app approved
    // for the Community Management API — LinkedIn requires that product to be the
    // only one on the app, so it cannot share the personal `linkedin-openid` app.
    'linkedin-pages' => [
        'client_id' => env('LINKEDIN_PAGES_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_PAGES_CLIENT_SECRET'),
        'redirect' => env('LINKEDIN_PAGES_REDIRECT_URI'),
        'api_version' => env('LINKEDIN_API_VERSION', LinkedInConnector::DEFAULT_VERSION),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v25.0'),
    ],

    'threads' => [
        'client_id' => env('THREADS_CLIENT_ID'),
        'client_secret' => env('THREADS_CLIENT_SECRET'),
        'redirect' => env('THREADS_REDIRECT_URI'),
    ],

    'klipy' => [
        'key' => env('KLIPY_API_KEY'),
        'share_trigger' => env('KLIPY_SHARE_TRIGGER', true),
        'rating' => env('KLIPY_RATING', 'pg-13'),
    ],

    'bluesky' => [
        // Self-hosters only: allow a PDS, handle domain or authorization server on a private
        // address (a PDS on the same LAN, split-horizon DNS, docker extra_hosts). https is still required.
        'allow_private_networks' => filter_var(env('BLUESKY_ALLOW_PRIVATE_NETWORKS', false), FILTER_VALIDATE_BOOL),
    ],

];
