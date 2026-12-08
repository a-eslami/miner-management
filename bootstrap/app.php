<?php

use App\Http\Middleware\IgnoreRememberMe;
use App\Http\Middleware\RequireCsrfToken;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StartSession;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Health check for the Docker health checks (nginx image and compose call GET /up).
            // It replaces the framework's `health: '/up'` page, which loads a script and fonts
            // from other origins (NFR-10). Like that route it is outside the "web" group: no
            // session, no cookies and no CSRF, so a probe every few seconds creates no session
            // files. The global middleware, including SecurityHeaders, still applies.
            Route::get('/up', function () {
                try {
                    Event::dispatch(new DiagnosingHealth);
                } catch (Throwable $e) {
                    report($e);

                    return response('Error', 500, ['Content-Type' => 'text/plain; charset=UTF-8']);
                }

                return response('OK', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
            })->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // NFR-2, NFR-10: first in the global stack, so it also wraps rendered error responses.
        $middleware->prepend(SecurityHeaders::class);

        // NFR-1, ADR-14: a CSRF token is always required; Sec-Fetch-Site alone is not enough.
        // 7.1, NFR-6: a profile picture GET never becomes the session's previous URL, so a form
        // posted without a Referer goes back to the form, not to the navigation's avatar image.
        // No priority entry: the list's framework StartSession also matches this subclass.
        // A9: no "remember me"; the `remember` field is dropped before Fortify's sign-in reads it.
        $middleware->web(append: [IgnoreRememberMe::class], replace: [
            PreventRequestForgery::class => RequireCsrfToken::class,
            FrameworkStartSession::class => StartSession::class,
        ]);

        // 5.5, 3.6, ADR-16: validated exactly as sent, so leading or trailing spaces are refused.
        $middleware->trimStrings(except: ['pool_url', 'worker_name']);

        // The health check answers during maintenance mode too, as the framework's did.
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $wantsJson = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($wantsJson);

        // NFR-4: never flash 2FA codes back into the session with old input.
        $exceptions->dontFlash(['code', 'recovery_code']);

        // 4.2, design "API contracts" > Conventions: one 404 for every cause (unknown URL,
        // missing model, another user's model through denyAsNotFound(), abort(404)), with debug
        // on or off. Render callbacks run after prepareException(), so each cause arrives here
        // as an HTTP exception with status 404; its message and class are never used.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($wantsJson) {
            if ($e->getStatusCode() !== 404) {
                return null;
            }

            // prepare() sets Content-Type, as the framework's own error rendering does; an unknown
            // URL's response never passes through the router, which would otherwise do it.
            return $wantsJson($request)
                ? response()->json(['message' => 'Not found.'], 404)
                : response()->view('errors.404', [], 404)->prepare($request);
        });

        // 4.4: a signed-out visitor whose form expired on a page that needs sign-in is sent to
        // the sign-in page, not shown the 419 page. A plain redirect, not redirect()->guest():
        // the "intended" URL would make the browser GET a URL that only accepts PATCH or POST.
        // TokenMismatchException arrives as HttpException(419) with the original as previous.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($wantsJson) {
            if ($e->getStatusCode() !== 419 || ! $e->getPrevious() instanceof TokenMismatchException) {
                return null;
            }

            $route = $request->route();

            if (! $route instanceof RoutingRoute || $request->user() !== null || ! Route::has('login')) {
                return null;
            }

            $requiresSignIn = collect(Route::gatherRouteMiddleware($route))
                ->filter(fn ($middleware) => is_string($middleware))
                ->contains(fn (string $middleware) => is_a(explode(':', $middleware, 2)[0], AuthenticatesRequests::class, true));

            if (! $requiresSignIn) {
                return null;
            }

            return $wantsJson($request)
                ? response()->json(['message' => 'Unauthenticated.'], 401)
                : redirect()->route('login');
        });
    })->create();
