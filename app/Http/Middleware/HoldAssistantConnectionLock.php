<?php

namespace App\Http\Middleware;

use App\Support\AssistantConnectionLock;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied to Passport's routes; only the one that issues tokens needs the lock.
 */
class HoldAssistantConnectionLock
{
    public function handle(Request $request, Closure $next): Response
    {
        $clientId = $request->getUser() ?? $request->input('client_id');

        if (! $request->routeIs('passport.token') || ! is_string($clientId)) {
            return $next($request);
        }

        try {
            return AssistantConnectionLock::hold($clientId, fn (): Response => $next($request));
        } catch (LockTimeoutException) {
            return response()->json(['error' => 'temporarily_unavailable'], 503, ['Retry-After' => '5']);
        }
    }
}
