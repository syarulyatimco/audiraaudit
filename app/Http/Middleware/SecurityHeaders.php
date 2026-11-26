<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser security headers (Phase 10 hardening). Everything is served from the app's own
 * origin. 'unsafe-inline'/'unsafe-eval' remain for scripts because the standard Alpine.js build
 * evaluates inline expressions; moving to the Alpine CSP build with nonces is tracked in
 * docs/SECURITY.md.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        // The Audira Reader task pane is hosted inside Excel (framed by Office on the web) and its
        // dialog pages talk to the pane through Office.js, so those pages set their own CSP with a
        // frame-ancestors allow-list and cannot use X-Frame-Options / COOP same-origin (ADR-052).
        $officeHosted = $request->routeIs('reader.taskpane', 'reader.connect', 'reader.connected');
        if (! $officeHosted) {
            $h->set('X-Frame-Options', 'DENY');
        }
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $h->set('Cross-Origin-Opener-Policy', $officeHosted ? 'unsafe-none' : 'same-origin');
        if (! $h->has('Content-Security-Policy')) {
            $h->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'");
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        // Authenticated pages carry client data: never cache them in shared or browser caches.
        if ($request->user()) {
            $h->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
