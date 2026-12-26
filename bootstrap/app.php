<?php

use App\Http\Controllers\InboundEmailController;
use App\Http\Middleware\EnsureOrganisationMember;
use App\Http\Middleware\RejectSuspendedUser;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outside the web group: the Email Worker has no session or CSRF token, and signs each request.
        then: function (): void {
            Route::post('/webhooks/inbound-email', InboundEmailController::class)
                ->middleware('throttle:120,1')
                ->name('webhooks.inbound-email');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Which proxies to trust is set by TRUSTED_PROXIES. The host comes from the request itself,
        // so a visitor cannot change it with a forwarded header.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->appendToGroup('web', [SecurityHeaders::class, RejectSuspendedUser::class]);
        $middleware->alias([
            'org.member' => EnsureOrganisationMember::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);
    })->create();
