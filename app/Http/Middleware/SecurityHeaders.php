<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser hardening headers on every response the application sends: pages, redirects, JSON and
 * error pages (NFR-2, NFR-10; design "SecurityHeaders", ADR-24).
 *
 * It is prepended to the global middleware stack, so it also wraps responses rendered from
 * exceptions (404 for an unknown URL, 419, 429, 500). A header that the controller already set is
 * never replaced; the profile picture route, for example, sends its own stricter CSP.
 */
class SecurityHeaders
{
    /**
     * NFR-10. No 'unsafe-inline' or 'unsafe-eval': pages use only same-origin scripts and styles
     * (the Vite build). `img-src data:` is for the 2FA QR code, which is an SVG data URI.
     */
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    /** NFR-2. */
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'X-Frame-Options' => 'DENY',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = self::HEADERS;

        // The CSP is left out only when debug mode is on, which is the developer overlay
        // (docker-compose.dev.yml): the Vite dev server serves scripts from another origin and
        // Laravel's debug error page uses inline scripts and styles. The reviewer stack runs with
        // APP_DEBUG=false and always sends it.
        if (! config('app.debug')) {
            $headers['Content-Security-Policy'] = self::CONTENT_SECURITY_POLICY;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // NFR-10: nothing shown to a signed-in user may be stored by the browser or a cache.
        // Cache-Control is always present (Symfony computes "no-cache, private" when nothing set
        // it), so the directive is added to whatever the response already says, never replaced.
        if ($this->maybeSignedIn($request) && ! $response->headers->hasCacheControlDirective('no-store')) {
            $response->headers->addCacheControlDirective('no-store');
        }

        return $response;
    }

    /**
     * Routes in the web group load the session, so $request->user() is authoritative there. An
     * unknown URL and /up run outside that group: the session is never read, and a signed-in
     * browser would look like a guest. There a session cookie counts as possibly signed in, which
     * also covers guests who already have a session; no-store on those responses is harmless.
     */
    private function maybeSignedIn(Request $request): bool
    {
        if ($request->user() !== null) {
            return true;
        }

        return ! $request->hasSession() && $request->cookies->has((string) config('session.cookie'));
    }
}
