<?php

namespace Tests\Support;

use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;

/**
 * The application's route table, filtered the ways the security tests need (design.md TS0, TS3
 * 2.6, TS5 6.4, TS6 NFR-1a and NFR-2). Call it after the application has booted.
 *
 * Middleware can be matched by alias ("auth", "throttle"), by alias with parameters
 * ("throttle:login"), or by class or interface name, which also matches middleware pulled in
 * through a group such as "web".
 */
final class RouteInventory
{
    /**
     * The application's GET routes that answer with something other than an HTML page (checked
     * against `php artisan route:list` in task 11a): the plain-text health check (outside the web
     * group) and the profile picture image. Fortify's JSON endpoints for password confirmation
     * status and 2FA setup were removed in task F1 (2.13, ADR-37). Redirect-only routes such as "home" stay HTML: a redirect's body is
     * text/html. Extend it when the app adds such routes; RouteInventoryTest fails on a name that is
     * no longer a GET route.
     */
    public const NON_HTML_GET_ROUTES = [
        'health',
        'profile-pictures.show',
    ];

    public const STATE_CHANGING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** @return Collection<int, Route> every route, in registration order */
    public static function routes(): Collection
    {
        return collect(self::router()->getRoutes()->getRoutes())->values();
    }

    /** @return Collection<int, Route> routes that answer GET (and HEAD) */
    public static function get(): Collection
    {
        return self::routes()->filter(static fn (Route $route): bool => in_array('GET', $route->methods(), true))->values();
    }

    /** @return Collection<int, Route> routes that accept POST, PUT, PATCH or DELETE */
    public static function stateChanging(): Collection
    {
        return self::routes()
            ->filter(static fn (Route $route): bool => array_intersect(self::STATE_CHANGING_METHODS, $route->methods()) !== [])
            ->values();
    }

    /**
     * GET routes in the "web" group that render HTML pages.
     *
     * @param  list<string>  $exceptNames  route names to leave out
     * @return Collection<int, Route>
     */
    public static function htmlPages(array $exceptNames = self::NON_HTML_GET_ROUTES): Collection
    {
        return self::get()
            ->filter(static fn (Route $route): bool => self::hasMiddleware($route, 'web')
                && ! in_array($route->getName(), $exceptNames, true))
            ->values();
    }

    /** @return Collection<int, Route> routes whose URI has the {parameter} (or {parameter?}) */
    public static function withParameter(string $parameter): Collection
    {
        return self::routes()
            ->filter(static fn (Route $route): bool => in_array($parameter, $route->parameterNames(), true))
            ->values();
    }

    /** @return Collection<int, Route> routes behind the given middleware (alias, alias:params, class or interface) */
    public static function withMiddleware(string $middleware): Collection
    {
        return self::routes()->filter(static fn (Route $route): bool => self::hasMiddleware($route, $middleware))->values();
    }

    /** @return Collection<int, Route> routes for signed-in users only (the auth middleware) */
    public static function authenticated(): Collection
    {
        return self::withMiddleware(AuthenticatesRequests::class);
    }

    /** @return Collection<int, Route> routes for visitors who are not signed in (the guest middleware) */
    public static function guestOnly(): Collection
    {
        return self::withMiddleware(RedirectIfAuthenticated::class);
    }

    public static function hasMiddleware(Route $route, string $middleware): bool
    {
        foreach (self::declaredMiddleware($route) as $declared) {
            if ($declared === $middleware || explode(':', $declared, 2)[0] === $middleware) {
                return true;
            }
        }

        foreach (self::resolvedMiddleware($route) as $resolved) {
            $class = explode(':', $resolved, 2)[0];

            if ($resolved === $middleware || $class === $middleware
                || (class_exists($class) && is_a($class, $middleware, true))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the middleware as declared on the route and its groups, e.g. "web", "auth:web" */
    public static function declaredMiddleware(Route $route): array
    {
        return array_values(array_map('strval', $route->gatherMiddleware()));
    }

    /**
     * @return list<string> the middleware classes the router will run, groups expanded, aliases
     *                      resolved and sorted by the middleware priority, e.g. "...\Authenticate:web"
     */
    public static function resolvedMiddleware(Route $route): array
    {
        return array_values(array_filter(
            array_map(static fn ($middleware) => is_string($middleware) ? $middleware : null, self::router()->gatherRouteMiddleware($route)),
        ));
    }

    /** "PATCH miners/{miner}/pool (miners.pool.update)" */
    public static function describe(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        return implode('|', $methods).' '.$route->uri().($route->getName() !== null ? ' ('.$route->getName().')' : '');
    }

    /**
     * A plain table of the routes, for a reviewed-inventory comparison.
     *
     * @return list<array{methods: string, uri: string, name: string|null, middleware: list<string>}>
     */
    public static function table(): array
    {
        return self::routes()->map(static fn (Route $route): array => [
            'methods' => implode('|', array_values(array_diff($route->methods(), ['HEAD']))),
            'uri' => $route->uri(),
            'name' => $route->getName(),
            'middleware' => self::declaredMiddleware($route),
        ])->all();
    }

    private static function router(): Router
    {
        // The router learns the middleware groups and aliases from the HTTP kernel when the kernel
        // is resolved (Kernel::setMiddlewareGroups syncs them). Before the first request of a test
        // it has not been, and "web" or "auth" would not resolve to classes.
        app(HttpKernel::class);

        return app('router');
    }
}
