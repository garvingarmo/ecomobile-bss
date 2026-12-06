<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every answer (EcoMobile security standard, section 5): HSTS over HTTPS, no sniffing, never
 * framed, a strict referrer policy, and a CSP the staff pages work with (own files, Google Fonts, Google Places for
 * the address search, Cloudflare Turnstile on sign-in). Inline scripts are still allowed ('unsafe-inline') for the
 * small page scripts; moving them to files with nonces is a later step.
 */
class SecurityHeaders
{
    public const CSP = "default-src 'self'; "
        ."script-src 'self' 'unsafe-inline' https://maps.googleapis.com https://challenges.cloudflare.com; "
        ."style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        ."font-src 'self' https://fonts.gstatic.com; "
        ."img-src 'self' data: https://maps.gstatic.com https://maps.googleapis.com; "
        ."connect-src 'self' https://maps.googleapis.com https://places.googleapis.com; "
        ."frame-src https://challenges.cloudflare.com; "
        ."frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'DENY');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (str_contains((string) $h->get('Content-Type'), 'text/html')) {
            $h->set('Content-Security-Policy', self::CSP);
        }

        return $response;
    }
}
