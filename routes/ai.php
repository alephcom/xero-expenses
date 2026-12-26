<?php

use App\Http\Middleware\RecheckXeroAccessForMcp;
use App\Http\Middleware\RejectSuspendedUser;
use App\Mcp\Servers\ExpenseReviewServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Http\Middleware\CheckToken;

if (! config('mcp.enabled')) {
    return;
}

// Discovery and client registration are public by design, and each registration stores a row.
Route::middleware('throttle:30,1')->group(function (): void {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', ExpenseReviewServer::class)
    ->middleware([
        'auth:api',
        CheckToken::using(Registrar::OAUTH_SCOPE),
        'throttle:120,1',
        RejectSuspendedUser::class,
        RecheckXeroAccessForMcp::class,
    ])
    ->name('mcp');
