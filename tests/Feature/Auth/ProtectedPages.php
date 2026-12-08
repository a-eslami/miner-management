<?php

namespace Tests\Feature\Auth;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert;
use Tests\Support\RouteInventory;

/**
 * The pages that only signed-in users may open (1.9, 1.10), taken from the route table and pinned
 * against a reviewed list, so that a page losing its auth middleware cannot silently drop out of
 * the tests that loop over them. Call after the application has booted.
 */
final class ProtectedPages
{
    /**
     * Every GET route that renders an HTML page behind the auth middleware (checked against
     * `php artisan route:list` in task 11b). Add a new signed-in page here.
     */
    public const PAGES = [
        'miners.create',
        'miners.index',
        'miners.show',
        'password.confirm',
        'profile.show',
        'settings.two-factor',
    ];

    /**
     * The only HTML pages a visitor may open without signing in: the home redirect, sign-in,
     * registration and the 2FA challenge (which itself needs a pending sign-in).
     */
    public const GUEST_PAGES = [
        'home',
        'login',
        'register',
        'two-factor.login',
    ];

    /**
     * The GET routes behind the auth middleware that answer with something other than a page:
     * the profile picture image. Fortify's 2FA and password-confirmation JSON endpoints were
     * removed in task F1 (2.13, ADR-37).
     */
    public const NON_PAGES = [
        'profile-pictures.show',
    ];

    /** @return Collection<int, Route> the HTML pages behind the auth middleware */
    public static function pages(): Collection
    {
        return RouteInventory::htmlPages()
            ->filter(static fn (Route $route): bool => RouteInventory::hasMiddleware($route, AuthenticatesRequests::class))
            ->values();
    }

    /** @return Collection<int, Route> every GET route behind the auth middleware, pages or not */
    public static function allGetRoutes(): Collection
    {
        return RouteInventory::get()
            ->filter(static fn (Route $route): bool => RouteInventory::hasMiddleware($route, AuthenticatesRequests::class))
            ->values();
    }

    /** @return list<string> sorted route names */
    public static function names(Collection $routes): array
    {
        return $routes->map(static fn (Route $route): string => (string) $route->getName())->sort()->values()->all();
    }

    /**
     * The route's relative URL with a real ID for each parameter. Fails on a parameter the caller
     * has no ID for, so a new parameterised route cannot be skipped or answered with a 404.
     *
     * @param  array<string, int|string>  $ids  route parameter name => an existing model's ID
     */
    public static function url(Route $route, array $ids): string
    {
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            Assert::assertArrayHasKey($name, $ids, RouteInventory::describe($route).": no real ID for {{$name}}; extend the test.");
            $parameters[$name] = $ids[$name];
        }

        return route((string) $route->getName(), $parameters, false);
    }
}
