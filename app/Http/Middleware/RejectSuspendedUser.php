<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Ends the session of a suspended user, and refuses their assistant's requests. */
class RejectSuspendedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Sessions from before a suspension stay dead after the user is restored.
        $stale = $user !== null && $request->hasSession()
            && (int) $request->session()->get('session_version', 0) !== (int) $user->session_version;

        if (! $user?->isSuspended() && ! $stale) {
            return $next($request);
        }

        abort_unless($request->hasSession(), 403);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['xero' => $user->isSuspended()
            ? __('Your access has been suspended.')
            : __('Please sign in again.')]);
    }
}
