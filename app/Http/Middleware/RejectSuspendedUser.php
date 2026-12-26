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
        if (! $request->user()?->isSuspended()) {
            return $next($request);
        }

        abort_unless($request->hasSession(), 403);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['xero' => __('Your access has been suspended.')]);
    }
}
