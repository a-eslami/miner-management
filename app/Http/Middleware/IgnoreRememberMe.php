<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app offers no "remember me" (design Appendix B, A9), but Fortify honours a `remember` field
 * on every request that signs a user in: POST /login (AttemptToAuthenticate, and
 * RedirectIfTwoFactorAuthenticatable, which keeps it in the session as `login.remember` for the
 * 2FA challenge) and POST /register (RegisteredUserController). This removes the field from
 * those requests before Fortify reads it, from every place $request->boolean() looks: the form
 * body, the JSON body and the query string.
 *
 * The 2FA challenge (POST /two-factor-challenge) needs nothing here: TwoFactorLoginRequest::
 * remember() reads only `login.remember` from the session, which the password step now always
 * writes as false.
 *
 * A request middleware, not Fortify::authenticateThrough(): that hook would mean restating
 * Fortify's whole login pipeline, and it does not reach registration.
 */
class IgnoreRememberMe
{
    /** Fortify's routes that pass `remember` to the guard. */
    private const ROUTES = ['login.store', 'register.store'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(...self::ROUTES)) {
            $request->request->remove('remember');
            $request->query->remove('remember');

            if ($request->isJson()) {
                $request->json()->remove('remember');
            }
        }

        return $next($request);
    }
}
