<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Master switch for the MCP endpoint and its OAuth routes. When off, none
    | of them are registered. Run "php artisan passport:keys" before enabling.
    | Organisations are separately opted in by their admins.
    |
    | Only for use with a Claude Team plan that is set not to train on your
    | data. Xero does not allow its data to be used to train AI models.
    |
    */

    'enabled' => filter_var(env('MCP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | OAuth clients may only register redirect URIs on these domains, given
    | with their scheme. The defaults cover the Claude apps and Claude Code.
    |
    */

    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'MCP_REDIRECT_DOMAINS',
        'https://claude.ai,https://claude.com,http://localhost,http://127.0.0.1',
    ))))),

    'custom_schemes' => [],

    'authorization_server' => null,

    /*
    |--------------------------------------------------------------------------
    | Token Lifetimes
    |--------------------------------------------------------------------------
    |
    | An assistant unused for longer than the refresh lifetime has to be
    | reconnected. Membership is checked on every call regardless.
    |
    */

    'access_token_minutes' => 60,

    'refresh_token_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | Xero Access Recheck
    |--------------------------------------------------------------------------
    |
    | Reviewer access granted by Sign in with Xero is normally rechecked at
    | sign-in. Assistants can stay connected without one, so their use also
    | triggers the recheck, at most once per user in this many hours.
    |
    */

    'xero_access_recheck_hours' => 6,

];
