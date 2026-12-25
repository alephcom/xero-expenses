<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        // Invitation links carry a secret in the path, so they must never leak through Referer.
        $headers->set('Referrer-Policy', $request->is('invite/*') ? 'no-referrer' : 'strict-origin-when-cross-origin');
        // Livewire/Alpine rely on inline scripts, so this is limited to the directives that are safe without a script-src.
        $policy = "frame-ancestors 'none'; base-uri 'self'; object-src 'none'";
        // Approving an AI assistant posts to this app, which redirects to the assistant. Browsers apply
        // form-action to every hop of that redirect, including ones the assistant's site adds, so it can't
        // be listed here. The OAuth server only redirects to URIs the client registered.
        if (! $request->routeIs('passport.authorizations.authorize')) {
            $policy .= "; form-action 'self'";
        }
        $headers->set('Content-Security-Policy', $policy);

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
