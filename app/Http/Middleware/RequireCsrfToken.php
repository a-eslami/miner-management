<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

/**
 * CSRF protection that always requires a valid token (NFR-1, ADR-14).
 *
 * Laravel 13's PreventRequestForgery lets a state-changing request through without a token when
 * the browser sends `Sec-Fetch-Site: same-origin` (hasValidOrigin()). NFR-1 asks for a valid
 * token on every state-changing request, so the origin shortcut is switched off here and only
 * tokensMatch() can let such a request through. Everything else is inherited unchanged: read
 * verbs, the except list, the XSRF-TOKEN cookie and the skip while running unit tests (tests
 * re-enable CSRF with Tests\TestCase::withRealCsrfProtection()).
 */
class RequireCsrfToken extends PreventRequestForgery
{
    /**
     * The Fetch Metadata header is never enough on its own: the token is always required.
     *
     * @param  Request  $request
     * @return bool
     */
    protected function hasValidOrigin($request)
    {
        return false;
    }
}
