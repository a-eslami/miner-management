<?php

namespace Tests\Feature\Support;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Self-checks for RouteInventory. Most classify routes this test registers, so they do not depend
 * on the application's route table, which later tasks change. Two read the application's routes on
 * purpose: test_ts0_non_html_get_routes_are_current_get_routes_of_the_application() checks that
 * RouteInventory::NON_HTML_GET_ROUTES names only current GET routes, and
 * test_ts8_fortify_sign_in_routes_use_route_throttle_middleware() checks Fortify's login.store and
 * two-factor.login.store.
 */
#[Group('support')]
final class RouteInventoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function () {
            Route::get('/__inventory/page', fn () => 'page')->name('inventory.page');
            Route::get('/__inventory/json', fn () => ['ok' => true])->name('inventory.json');
            Route::middleware('guest')->post('/__inventory/guest-form', fn () => 'ok')->name('inventory.guest-form');
            // Declared throttle-first on purpose: the router must still run auth before throttle.
            Route::middleware(['throttle:inventory-probe', 'auth'])
                ->patch('/__inventory/miners/{miner}/pool', fn () => 'ok')->name('inventory.miner.pool');
            Route::middleware('auth')->get('/__inventory/users/{user}/picture', fn () => 'ok')->name('inventory.user.picture');
            Route::middleware('auth')->delete('/__inventory/things/{thing?}', fn () => 'ok')->name('inventory.thing.delete');
        });

        Route::put('/__inventory/outside-web', fn () => 'ok')->name('inventory.outside-web');
    }

    public function test_ts0_filters_by_method(): void
    {
        $get = self::names(RouteInventory::get());
        $changing = self::names(RouteInventory::stateChanging());

        $this->assertSame(['inventory.json', 'inventory.page', 'inventory.user.picture'], $get);
        $this->assertSame(['inventory.guest-form', 'inventory.miner.pool', 'inventory.outside-web', 'inventory.thing.delete'], $changing);
    }

    public function test_ts0_html_pages_are_get_routes_in_the_web_group_minus_exclusions(): void
    {
        $this->assertSame(['inventory.page', 'inventory.user.picture'], self::names(RouteInventory::htmlPages(['inventory.json'])));
        $this->assertSame(['inventory.json', 'inventory.page', 'inventory.user.picture'], self::names(RouteInventory::htmlPages([])));
    }

    /**
     * Task 11a: the exclusion list names only routes the application still has, and only GET ones,
     * so a removed route (such as the old storage.local) cannot linger in it unnoticed.
     */
    public function test_ts0_non_html_get_routes_are_current_get_routes_of_the_application(): void
    {
        $appGetRoutes = RouteInventory::get()
            ->map(fn (RoutingRoute $route) => $route->getName())
            ->reject(fn (?string $name) => $name === null || str_starts_with($name, 'inventory.'))
            ->all();

        foreach (RouteInventory::NON_HTML_GET_ROUTES as $name) {
            $this->assertContains($name, $appGetRoutes, "{$name} is a GET route of the application.");
        }

        $this->assertNotContains('storage.local', $appGetRoutes, 'The local disk serves no files any more.');
        $this->assertSame(
            array_values(array_unique(RouteInventory::NON_HTML_GET_ROUTES)),
            RouteInventory::NON_HTML_GET_ROUTES,
            'No duplicates.',
        );

        // They are left out of the HTML pages; the health check is outside the web group anyway.
        $pages = RouteInventory::htmlPages()->map(fn (RoutingRoute $route) => $route->getName())->all();
        $this->assertSame([], array_values(array_intersect(RouteInventory::NON_HTML_GET_ROUTES, $pages)));
        $this->assertContains('miners.index', $pages, 'Control: real pages are kept.');
        $this->assertContains('settings.two-factor', $pages);
    }

    public function test_ts0_filters_by_route_parameter(): void
    {
        $this->assertSame(['inventory.miner.pool'], self::names(RouteInventory::withParameter('miner')));
        $this->assertSame(['inventory.user.picture'], self::names(RouteInventory::withParameter('user')));
        $this->assertSame(['inventory.thing.delete'], self::names(RouteInventory::withParameter('thing')), 'Optional parameters count.');
    }

    public function test_ts0_filters_guest_and_signed_in_routes(): void
    {
        $this->assertSame(['inventory.miner.pool', 'inventory.thing.delete', 'inventory.user.picture'], self::names(RouteInventory::authenticated()));
        $this->assertSame(['inventory.guest-form'], self::names(RouteInventory::guestOnly()));
    }

    public function test_ts0_matches_middleware_by_alias_parameters_class_and_group_member(): void
    {
        $expected = ['inventory.miner.pool'];

        $this->assertSame($expected, self::names(RouteInventory::withMiddleware('throttle')));
        $this->assertSame($expected, self::names(RouteInventory::withMiddleware('throttle:inventory-probe')));
        $this->assertSame($expected, self::names(RouteInventory::withMiddleware(ThrottleRequests::class)));
        $this->assertSame([], self::names(RouteInventory::withMiddleware('throttle:other')));

        $csrf = self::names(RouteInventory::withMiddleware(PreventRequestForgery::class));
        $this->assertContains('inventory.page', $csrf, 'Matched through the web group.');
        $this->assertNotContains('inventory.outside-web', $csrf);
    }

    public function test_ts0_describe_and_table(): void
    {
        $route = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'inventory.miner.pool');

        $this->assertSame('PATCH __inventory/miners/{miner}/pool (inventory.miner.pool)', RouteInventory::describe($route));
        $this->assertContains(
            ['methods' => 'GET', 'uri' => '__inventory/page', 'name' => 'inventory.page', 'middleware' => ['web']],
            RouteInventory::table(),
        );
    }

    /** TS8 "middleware order on the pool route": the router sorts by priority, not by declaration. */
    public function test_ts8_resolved_order_is_auth_then_throttle_then_bindings(): void
    {
        $route = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'inventory.miner.pool');
        $resolved = array_map(static fn (string $m): string => explode(':', $m, 2)[0], RouteInventory::resolvedMiddleware($route));

        $auth = array_search(Authenticate::class, $resolved, true);
        $throttle = array_search(ThrottleRequests::class, $resolved, true);
        $bindings = array_search(SubstituteBindings::class, $resolved, true);

        $this->assertSame(['web', 'throttle:inventory-probe', 'auth'], RouteInventory::declaredMiddleware($route));
        $this->assertIsInt($auth);
        $this->assertIsInt($throttle);
        $this->assertIsInt($bindings);
        $this->assertLessThan($throttle, $auth);
        $this->assertLessThan($bindings, $throttle);
    }

    /** TS8: Fortify's login and 2FA challenge POSTs are throttled by route middleware (429). */
    public function test_ts8_fortify_sign_in_routes_use_route_throttle_middleware(): void
    {
        $login = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'login.store');
        $challenge = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'two-factor.login.store');

        $this->assertSame('login', config('fortify.limiters.login'));
        $this->assertContains('throttle:login', RouteInventory::declaredMiddleware($login));
        $this->assertContains('throttle:two-factor', RouteInventory::declaredMiddleware($challenge));
        $this->assertTrue(RouteInventory::hasMiddleware($login, 'guest'));
    }

    /**
     * @param  Collection<int, RoutingRoute>  $routes
     * @return list<string> names of the routes this test registered, sorted
     */
    private static function names(Collection $routes): array
    {
        return $routes->map(fn (RoutingRoute $route) => (string) $route->getName())
            ->filter(fn (string $name) => str_starts_with($name, 'inventory.'))
            ->sort()->values()->all();
    }
}
