<?php

use App\Support\SentryScrubber;

/*
 * Error reporting only, and only when SENTRY_LARAVEL_DSN is set. This app holds customers' financial data,
 * so request bodies, log lines, SQL values and outgoing request details are not sent.
 */
return [
    // The setup checklist shipped with the SDK has been reviewed; tracing and logs are left off on purpose.
    'agent_setup_complete' => true,

    'dsn' => env('SENTRY_LARAVEL_DSN'),
    'release' => env('SENTRY_RELEASE'),
    'environment' => env('SENTRY_ENVIRONMENT'),
    'send_default_pii' => false,
    'max_request_body_size' => 'none',
    'before_send' => [SentryScrubber::class, 'beforeSend'],
    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        'sql_bindings' => false,
        'queue_info' => true,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],
];
