<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\RequireCsrfToken;
use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Auth\ProtectedPages;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\ImageFixtures;
use Tests\Support\RouteInventory;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * NFR-1a: every state-changing form and endpoint requires a valid CSRF token (task 11c; design TS1
 * "CSRF", TS6 NFR-1a, TS8 2; traceability row NFR-1a).
 *
 * The routes come from the route table (RouteInventory::stateChanging()) and the set is pinned
 * against the scenarios below, so a new POST, PUT, PATCH or DELETE route fails here until it has
 * one. Each scenario sends a request that would succeed with a valid token, as the role the route
 * needs (a guest, a signed-in user, or one with a recent password confirmation), and reads the
 * state that request would change. Refused variants (no token, a wrong token, and no token with
 * `Sec-Fetch-Site: same-origin`) must get 419 and change nothing; the same request with the
 * session's token must change that state (a per-route positive control).
 *
 * The checker is proved sensitive in the same class: with RequireCsrfToken taken out of the web
 * group, or replaced by the framework's PreventRequestForgery, it reports the routes.
 */
final class CsrfProtectionTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const TOKEN = 'minertest-session-csrf-token-0123456789';

    private const PASSWORD = 'violet-anchor-47-maple';

    private const IP = '203.0.113.7';

    /** The refused variants: request data added to the scenario's, and extra headers. */
    private const NO_TOKEN = 'no token';

    private const WRONG_TOKEN = 'wrong token';

    private const SAME_ORIGIN = 'no token, Sec-Fetch-Site: same-origin';

    private FixedClockGoogle2FA $engine;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Storage::fake('profile_pictures');
        $this->engine = $this->useFixedTwoFactorClock();
        $this->withRealCsrfProtection();
    }

    #[Group('req-nfr1')]
    #[Group('req-nfr1a')]
    public function test_nfr1_every_state_changing_route_requires_csrf_token(): void
    {
        $routes = $this->stateChangingRoutes();

        $this->assertSame([], $this->violations($routes, [self::NO_TOKEN, self::WRONG_TOKEN, self::SAME_ORIGIN]));

        // Control, per route: the same request with the session's token goes through and changes
        // the state the refused variants left alone, so each 419 above is about the token only.
        $failures = [];

        foreach ($routes as $route) {
            $scenario = $this->scenario($route);
            [$response, $before, $after] = $this->send($route, $scenario, ['_token' => self::TOKEN], ['Sec-Fetch-Site' => 'same-origin']);

            if ($response->getStatusCode() === 419 || $before === $after) {
                $failures[] = RouteInventory::describe($route).': with a valid token, status '.$response->getStatusCode()
                    .', state '.var_export($before, true).' -> '.var_export($after, true);
            }
        }

        $this->assertSame([], $failures, 'Control: a valid token lets every request through.');
    }

    /** The spot checks the design names, after every refused request of the main test. */
    #[Group('req-nfr1')]
    #[Group('req-nfr1a')]
    public function test_nfr1_refused_requests_leave_miners_users_and_pictures_unchanged(): void
    {
        $users = User::query()->count();

        $this->assertSame([], $this->violations($this->stateChangingRoutes(), [self::NO_TOKEN, self::SAME_ORIGIN]));

        // The pool-URL scenarios each asked to change their miner to a changed-<n> URL.
        $this->assertGreaterThan(0, DB::table('miners')->count(), 'Control: the pool-URL scenarios created miners.');
        $this->assertSame(0, DB::table('miners')->where('pool_url', 'like', 'stratum+ssl://changed-%')->count(), 'No pool URL changed.');
        $this->assertSame(0, PoolChangeLog::query()->count(), 'No audit entry was written.');
        $this->assertSame([], Storage::disk('profile_pictures')->allFiles(), 'No picture was stored.');
        $this->assertSame(0, DB::table('users')->whereNotNull('profile_picture_path')->count());
        $this->assertSame(0, DB::table('users')->whereNotNull('two_factor_confirmed_at')->where('email', 'like', 'confirm-%')->count());
        // Each scenario made its own users; the refused registrations added none.
        $this->assertSame(0, User::query()->where('email', 'like', 'new-%')->count(), 'No account was registered.');
        $this->assertGreaterThan($users, User::query()->count(), 'Control: the scenarios did create their fixture users.');
    }

    /**
     * 4.4 and design "API contracts": a guest without a token on a route that needs sign-in is sent
     * to the sign-in page (JSON: 401), never shown 419, and nothing changes. The redirect is the
     * auth check's answer, so this is not the CSRF evidence; the test above is.
     */
    #[Group('req-nfr1')]
    #[Group('req-nfr1a')]
    #[Group('req-4.4')]
    public function test_nfr1_guest_without_token_on_sign_in_routes_is_sent_to_sign_in(): void
    {
        $routes = RouteInventory::stateChanging()
            ->filter(static fn (Route $route): bool => RouteInventory::hasMiddleware($route, 'auth'))
            ->values();
        $this->assertCount(9, $routes, 'logout, miners, pool URL, picture, password confirmation and the four 2FA routes.');

        $failures = [];

        foreach ($routes as $route) {
            $scenario = ['actor' => null] + $this->scenario($route);
            [$response, $before, $after] = $this->send($route, $scenario, [], []);

            if (! $response->isRedirect(route('login'))) {
                $failures[] = RouteInventory::describe($route).': status '.$response->getStatusCode().', expected a redirect to sign-in';
            }

            if ($before !== $after) {
                $failures[] = RouteInventory::describe($route).': state changed';
            }

            $this->freshBrowser();
            $json = $this->json($this->method($route), ProtectedPages::url($route, $scenario['params']));

            if ($json->getStatusCode() !== 401 || $json->json() !== ['message' => 'Unauthenticated.']) {
                $failures[] = RouteInventory::describe($route).' (JSON): status '.$json->getStatusCode();
            }
        }

        $this->assertSame([], $failures);
        $this->assertGuest();
    }

    /**
     * Mutation check: with RequireCsrfToken taken out of the web group, the same checker reports
     * every state-changing route. So the main test fails if the middleware is ever removed.
     */
    #[Group('req-nfr1')]
    #[Group('req-nfr1a')]
    public function test_nfr1_checker_reports_every_route_when_csrf_middleware_is_removed(): void
    {
        $routes = $this->stateChangingRoutes();

        $this->replaceInWebGroup(RequireCsrfToken::class, null);

        $violations = $this->violations($routes, [self::NO_TOKEN, self::WRONG_TOKEN, self::SAME_ORIGIN]);

        $this->assertSame($this->names($routes), array_keys($violations), 'Every route is reported without the middleware.');
    }

    /**
     * Mutation check for ADR-14: Laravel 13's own PreventRequestForgery lets a request without a
     * token through on `Sec-Fetch-Site: same-origin`. With it in place of RequireCsrfToken, the
     * same-origin variant is reported for every route, while the plain no-token variant is still
     * refused. So the same-origin assertion in the main test is what pins RequireCsrfToken.
     */
    #[Group('req-nfr1')]
    #[Group('req-nfr1a')]
    public function test_nfr1_checker_reports_same_origin_bypass_with_the_framework_middleware(): void
    {
        $routes = $this->stateChangingRoutes();

        $this->replaceInWebGroup(RequireCsrfToken::class, PreventRequestForgery::class);

        $this->assertSame([], $this->violations($routes, [self::NO_TOKEN]), 'Control: no token and no header is still refused.');
        $this->assertSame($this->names($routes), array_keys($this->violations($routes, [self::SAME_ORIGIN])));
    }

    /**
     * Every state-changing route, with the role partition pinned: each is either guest-only or
     * behind auth, and each has a scenario below.
     *
     * @return list<Route>
     */
    private function stateChangingRoutes(): array
    {
        $routes = RouteInventory::stateChanging()->sortBy(static fn (Route $route): string => (string) $route->getName())->values();

        $this->assertSame([
            'login.store',
            'logout',
            'miners.pool-url.update',
            'miners.store',
            'password.confirm.store',
            'profile-pictures.store',
            'register.store',
            'two-factor.confirm',
            'two-factor.disable',
            'two-factor.enable',
            'two-factor.login.store',
            'two-factor.regenerate-recovery-codes',
        ], $this->names($routes), 'A new state-changing route needs a scenario in this test.');

        foreach ($routes as $route) {
            $this->assertTrue(RouteInventory::hasMiddleware($route, RequireCsrfToken::class), RouteInventory::describe($route).' runs RequireCsrfToken.');
            $this->assertSame($this->scenario($route)['role'], $this->role($route), RouteInventory::describe($route).': the scenario uses the role the route needs.');
        }

        return $routes->all();
    }

    /** The role a route needs, read from its middleware. */
    private function role(Route $route): string
    {
        $guest = RouteInventory::hasMiddleware($route, 'guest');
        $auth = RouteInventory::hasMiddleware($route, 'auth');
        $this->assertTrue($guest xor $auth, RouteInventory::describe($route).' is either guest-only or behind auth.');

        if ($guest) {
            return 'guest';
        }

        return RouteInventory::hasMiddleware($route, 'password.confirm') ? 'confirmed' : 'user';
    }

    /**
     * Send each refused variant to each route and collect what went wrong: a status other than 419
     * with the expired-page text, or a change to the scenario's state.
     *
     * @param  list<Route>  $routes
     * @param  list<string>  $variants
     * @return array<string, list<string>> route name => problems
     */
    private function violations(array $routes, array $variants): array
    {
        $violations = [];

        foreach ($routes as $route) {
            foreach ($variants as $variant) {
                [$data, $headers] = match ($variant) {
                    self::NO_TOKEN => [[], []],
                    self::WRONG_TOKEN => [['_token' => 'minertest-wrong-token'], []],
                    self::SAME_ORIGIN => [[], ['Sec-Fetch-Site' => 'same-origin', 'Origin' => rtrim((string) config('app.url'), '/')]],
                };

                [$response, $before, $after] = $this->send($route, $this->scenario($route), $data, $headers);
                $where = RouteInventory::describe($route).' ['.$variant.']';

                if ($response->getStatusCode() !== 419) {
                    $violations[(string) $route->getName()][] = $where.': status '.$response->getStatusCode().', expected 419';
                } elseif (! str_contains((string) $response->getContent(), 'This page expired. Reload it and try again.')) {
                    $violations[(string) $route->getName()][] = $where.': 419 without the expired-page text';
                }

                if ($before !== $after) {
                    $violations[(string) $route->getName()][] = $where.': state changed '.var_export($before, true).' -> '.var_export($after, true);
                }
            }
        }

        return $violations;
    }

    /**
     * One request from a new browser whose session holds TOKEN: the scenario's actor and session,
     * its data plus $data, and $headers.
     *
     * @param  array{actor: User|null, session: array<string, mixed>, params: array<string, int>, data: Closure(): array<string, mixed>, state: Closure(): mixed}  $scenario
     * @param  array<string, string>  $data
     * @param  array<string, string>  $headers
     * @return array{0: TestResponse, 1: mixed, 2: mixed} the response and the state before and after
     */
    private function send(Route $route, array $scenario, array $data, array $headers): array
    {
        $this->freshBrowser();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);

        if ($scenario['actor'] !== null) {
            $this->actingAs($scenario['actor']);
        }

        $this->withSession(['_token' => self::TOKEN] + $scenario['session']);

        $before = ($scenario['state'])();
        $uri = ProtectedPages::url($route, $scenario['params']);
        $payload = ($scenario['data'])() + $data;

        $response = match ($this->method($route)) {
            'POST' => $this->post($uri, $payload, $headers),
            'PUT' => $this->put($uri, $payload, $headers),
            'PATCH' => $this->patch($uri, $payload, $headers),
            'DELETE' => $this->delete($uri, $payload, $headers),
        };

        return [$response, $before, ($scenario['state'])()];
    }

    private function method(Route $route): string
    {
        $methods = array_values(array_intersect(RouteInventory::STATE_CHANGING_METHODS, $route->methods()));
        $this->assertCount(1, $methods, RouteInventory::describe($route));

        return $methods[0];
    }

    /**
     * A fresh scenario for the route: new fixture records every time, so a request that does go
     * through (in the mutation checks) cannot affect the next one.
     *
     * @return array{role: string, actor: User|null, session: array<string, mixed>, params: array<string, int>, data: Closure(): array<string, mixed>, state: Closure(): mixed}
     */
    private function scenario(Route $route): array
    {
        $name = (string) $route->getName();
        $n = ++$this->sequence;
        $confirmed = ['auth.password_confirmed_at' => now()->unix()];
        $raw = static fn (User $user, string $column): mixed => DB::table('users')->where('id', $user->id)->value($column);

        switch ($name) {
            case 'login.store':
                $user = $this->newUser();

                return $this->make('guest', null, [], [], ['email' => $user->email, 'password' => self::PASSWORD], fn (): bool => $this->isAuthenticated('web'));

            case 'register.store':
                $email = "new-{$n}@example.com";

                return $this->make('guest', null, [], [], [
                    'name' => "New User {$n}",
                    'email' => $email,
                    'password' => self::PASSWORD,
                    'password_confirmation' => self::PASSWORD,
                ], static fn (): bool => User::query()->where('email', $email)->exists());

            case 'two-factor.login.store':
                $user = $this->enableTwoFactorFor($this->newUser());

                return $this->make('guest', null, ['login.id' => $user->id, 'login.remember' => false], [], fn (): array => ['code' => Totp::code($user, $this->engine)], fn (): bool => $this->isAuthenticated('web'));

            case 'logout':
                return $this->make('user', $this->newUser(), [], [], [], fn (): bool => $this->isAuthenticated('web'));

            case 'miners.store':
                $user = $this->newUser();

                return $this->make('user', $user, [], [], [
                    'name' => "Rig {$n}",
                    'ip_address' => '192.0.2.'.($n % 250 + 1),
                    'pool_url' => "stratum+tcp://pool-{$n}.example.com:3333",
                    'worker_name' => "rig-{$n}",
                ], static fn (): int => Miner::query()->where('user_id', $user->id)->count());

            case 'miners.pool-url.update':
                $user = $this->newUser();
                $miner = Miner::factory()->for($user)->create(['pool_url' => "stratum+tcp://pool-{$n}.example.com:3333"]);

                return $this->make('user', $user, [], ['miner' => $miner->id], ['pool_url' => "stratum+ssl://changed-{$n}.example.com:4444"], static fn (): array => [
                    DB::table('miners')->where('id', $miner->id)->value('pool_url'),
                    PoolChangeLog::query()->where('miner_id', $miner->id)->count(),
                ]);

            case 'profile-pictures.store':
                $user = $this->newUser();

                return $this->make('user', $user, [], [], static fn (): array => [
                    'picture' => ImageFixtures::upload(ImageFixtures::png(), 'avatar.png', 'image/png'),
                ], static fn (): array => [Storage::disk('profile_pictures')->allFiles(), $raw($user, 'profile_picture_path')]);

            case 'password.confirm.store':
                return $this->make('user', $this->newUser(), [], [], ['password' => self::PASSWORD], fn (): mixed => $this->app['session.store']->get('auth.password_confirmed_at'));

            case 'two-factor.enable':
                $user = $this->newUser();

                return $this->make('confirmed', $user, $confirmed, [], [], static fn (): mixed => $raw($user, 'two_factor_secret'));

            case 'two-factor.confirm':
                $user = $this->enableTwoFactorFor($this->newUser("confirm-{$n}@example.com"), confirmed: false);

                return $this->make('confirmed', $user, $confirmed, [], fn (): array => ['code' => Totp::code($user, $this->engine)], static fn (): mixed => $raw($user, 'two_factor_confirmed_at'));

            case 'two-factor.disable':
                $user = $this->enableTwoFactorFor($this->newUser());

                return $this->make('confirmed', $user, $confirmed, [], [], static fn (): mixed => $raw($user, 'two_factor_secret'));

            case 'two-factor.regenerate-recovery-codes':
                $user = $this->enableTwoFactorFor($this->newUser());

                return $this->make('confirmed', $user, $confirmed, [], [], static fn (): mixed => $raw($user, 'two_factor_recovery_codes'));
        }

        $this->fail(RouteInventory::describe($route).' has no CSRF scenario; add one.');
    }

    /**
     * @param  array<string, mixed>  $session
     * @param  array<string, int>  $params
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $data
     * @return array{role: string, actor: User|null, session: array<string, mixed>, params: array<string, int>, data: Closure(): array<string, mixed>, state: Closure(): mixed}
     */
    private function make(string $role, ?User $actor, array $session, array $params, array|Closure $data, Closure $state): array
    {
        return [
            'role' => $role,
            'actor' => $actor,
            'session' => $session,
            'params' => $params,
            'data' => $data instanceof Closure ? $data : static fn (): array => $data,
            'state' => $state,
        ];
    }

    private function newUser(?string $email = null): User
    {
        $n = ++$this->sequence;

        return User::factory()->create([
            'name' => "Fixture User {$n}",
            'email' => $email ?? "fixture-{$n}@example.com",
            'password' => self::PASSWORD,
        ])->fresh();
    }

    /** Take $class out of the web group, or put $replacement in its place, through the HTTP kernel. */
    private function replaceInWebGroup(string $class, ?string $replacement): void
    {
        $kernel = $this->app->make(HttpKernel::class);
        $this->assertInstanceOf(Kernel::class, $kernel);

        $groups = $kernel->getMiddlewareGroups();
        $this->assertContains($class, $groups['web'], 'Precondition: the web group runs '.$class.'.');

        $groups['web'] = array_values(array_filter(
            array_map(static fn (string $middleware): ?string => $middleware === $class ? $replacement : $middleware, $groups['web']),
        ));
        $kernel->setMiddlewareGroups($groups);

        $this->assertNotContains($class, $this->app->make(HttpKernel::class)->getMiddlewareGroups()['web']);
    }

    /**
     * @param  iterable<Route>  $routes
     * @return list<string>
     */
    private function names(iterable $routes): array
    {
        $names = [];

        foreach ($routes as $route) {
            $names[] = (string) $route->getName();
        }

        sort($names);

        return $names;
    }
}
