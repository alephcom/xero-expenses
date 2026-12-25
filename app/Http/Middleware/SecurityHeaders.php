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
        $headers->set('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action 'self'");

        // The document page previews its own file in a frame. object-src is left out because it can
        // stop the browser's built-in PDF viewer.
        if ($request->routeIs('orgs.documents.file')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
            $headers->set('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
