<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every answer (EcoMobile security standard, section 5): HSTS over HTTPS, no sniffing, never
 * framed, a strict referrer policy, and a CSP the staff pages work with (own files, Google Fonts, Google Places for
 * the address search, Cloudflare Turnstile on sign-in). No inline scripts: page scripts live in public/js/staff.js.
 * Inline styles are still allowed (style attributes on the pages).
 */
class SecurityHeaders
{
    public const CSP = "default-src 'self'; "
        // Scripts: own files only (no inline scripts), Google Maps / Places as Google documents it for Maps JS
        // ('unsafe-eval' and blob: are part of Google's list), Cloudflare Turnstile.
        ."script-src 'self' https://*.googleapis.com https://*.gstatic.com https://challenges.cloudflare.com 'unsafe-eval' blob:; "
        ."style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        ."font-src 'self' https://fonts.gstatic.com; "
        ."img-src 'self' data: https://*.googleapis.com https://*.gstatic.com https://*.google.com https://*.googleusercontent.com; "
        ."connect-src 'self' https://*.googleapis.com https://*.google.com https://*.gstatic.com data: blob:; "
        ."frame-src https://challenges.cloudflare.com https://*.google.com; "
        ."worker-src blob:; "
        ."frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'";

    /** Search engines and AI crawlers: do not index, follow, keep, quote, or use for AI. */
    public const ROBOTS = 'noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate, noai, noimageai';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'DENY');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        // never in search engines or AI (owner, Dec 9 2026): every answer, pages, API and files alike
        $h->set('X-Robots-Tag', self::ROBOTS);
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (str_contains((string) $h->get('Content-Type'), 'text/html')) {
            // a page whose form posts to a payment gateway (the card form) names it; nothing else may
            $extra = (string) $request->attributes->get('csp.form-action', '');
            $csp = preg_match('#^https://[a-z0-9.-]+$#', $extra) ? str_replace("form-action 'self'", "form-action 'self' ".$extra, self::CSP) : self::CSP;
            // the Stripe card page: Stripe's script, its secure card field (frames) and its API, as Stripe documents for Elements
            if ($request->attributes->get('csp.stripe')) {
                $csp = str_replace(["script-src 'self'", 'frame-src ', "connect-src 'self'"],
                    ["script-src 'self' https://js.stripe.com", 'frame-src https://js.stripe.com https://hooks.stripe.com ', "connect-src 'self' https://api.stripe.com"], $csp);
            }
            $h->set('Content-Security-Policy', $csp);
        }

        return $response;
    }
}
