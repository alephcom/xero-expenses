<?php

namespace App\Http\Middleware;

use App\Support\AssistantConnectionLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied to Passport's routes; only the one that issues tokens needs the lock.
 */
class HoldAssistantConnectionLock
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('passport.token')) {
            return $next($request);
        }

        // A client may identify itself either way. Lock both, so it can't name one and use the other.
        $clientIds = array_values(array_filter([$request->input('client_id'), $request->getUser()], is_string(...)));

        return AssistantConnectionLock::hold($clientIds, fn (): Response => $next($request));
    }
}
