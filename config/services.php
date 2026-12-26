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

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-6'),
        'effort' => env('ANTHROPIC_EFFORT', 'medium'),
        'queue' => env('DOCUMENTS_QUEUE', 'documents'),
        'heif_convert' => env('HEIF_CONVERT_PATH', 'heif-convert'),
        // US dollars per million input and output tokens, for cost estimates only.
        'prices' => [
            'claude-opus-5-6' => [4.0, 20.0],
            'claude-sonnet-5-6' => [2.0, 10.0],
            'claude-haiku-5-5' => [0.1, 0.5],
        ],
    ],

    'inbound_email' => [
        // The host part of forwarding addresses. Email intake is off while this or the secret is empty.
        'domain' => env('INBOUND_EMAIL_DOMAIN'),
        // Shared with the Email Worker. The previous one is also accepted, so it can be changed without losing mail.
        'secrets' => [env('INBOUND_EMAIL_SECRET'), env('INBOUND_EMAIL_PREVIOUS_SECRET')],
        'daily_limit' => (int) env('INBOUND_EMAIL_DAILY_LIMIT', 50),
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    ],

    /** Linked from the admin area's health page. */
    'sentry_dashboard_url' => env('SENTRY_DASHBOARD_URL'),

    'xero' => [
        'client_id' => env('XERO_CLIENT_ID'),
        'client_secret' => env('XERO_CLIENT_SECRET'),
        'redirect' => env('XERO_REDIRECT_URI', env('APP_URL').'/xero/callback'),
        'bootstrap_email' => env('XERO_BOOTSTRAP_EMAIL'),
        'allow_open_signup' => filter_var(env('XERO_ALLOW_OPEN_SIGNUP', false), FILTER_VALIDATE_BOOLEAN),
        'sso_auto_reviewer_access' => filter_var(env('XERO_SSO_AUTO_REVIEWER_ACCESS', true), FILTER_VALIDATE_BOOLEAN),
        'authorize_url' => 'https://login.xero.com/identity/connect/authorize',
        'token_url' => 'https://identity.xero.com/connect/token',
        'connections_url' => 'https://api.xero.com/connections',
        'api_base' => 'https://api.xero.com/api.xro/2.0',
        'scopes' => explode(' ', env('XERO_SCOPES', 'offline_access accounting.invoices accounting.banktransactions accounting.attachments accounting.contacts accounting.settings')),
        'sso' => [
            'remember' => filter_var(env('XERO_SSO_REMEMBER', false), FILTER_VALIDATE_BOOLEAN),
            'scopes' => explode(' ', env('XERO_SSO_SCOPES', 'openid profile email')),
            'issuer' => env('XERO_SSO_ISSUER', 'https://identity.xero.com'),
            'jwks_uri' => env('XERO_SSO_JWKS_URI', 'https://identity.xero.com/.well-known/openid-configuration/jwks'),
        ],
    ],

];
