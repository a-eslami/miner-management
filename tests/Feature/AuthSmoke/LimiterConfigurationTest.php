<?php

namespace Tests\Feature\AuthSmoke;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 5: the named limiters Fortify's routes use, defined in AppServiceProvider (design "Limiters
 * and password policy", "Added limits"), and the passkeys leftovers of task 1 removed.
 */
final class LimiterConfigurationTest extends TestCase
{
    #[Group('req-10.8')]
    public function test_10_8_fortify_uses_the_login_and_two_factor_limiters_and_nothing_is_left_for_passkeys(): void
    {
        $this->assertSame(['login' => 'login', 'two-factor' => 'two-factor'], config('fortify.limiters'));
        $this->assertNull(RateLimiter::limiter('passkeys'));
        $this->assertFalse(in_array('passkeys', config('fortify.features'), true));
        $this->assertSame([], array_values(array_filter(
            array_keys(app('router')->getRoutes()->getRoutesByName()),
            static fn (string $name): bool => str_contains($name, 'passkey'),
        )), 'No passkey route.');
    }

    #[Group('req-1.7')]
    #[Group('req-10.5')]
    public function test_1_7_10_5_login_limits_are_per_lowercased_email_and_ip_and_per_ip_with_separate_keys(): void
    {
        $request = Request::create('/login', 'POST', ['email' => 'Alice@Example.COM'], server: ['REMOTE_ADDR' => '198.51.100.1']);

        $limits = $this->limits('login', $request);

        $this->assertSame([
            ['login:alice@example.com|198.51.100.1', 5, 60],
            ['login-ip:198.51.100.1', 20, 60],
        ], $limits);
    }

    #[Group('req-2.10')]
    #[Group('req-10.4')]
    public function test_2_10_10_4_two_factor_limits_are_per_pending_sign_in_per_minute_and_per_hour(): void
    {
        $request = Request::create('/two-factor-challenge', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7']);
        $session = $this->app['session']->driver();
        $session->put('login.id', 42);
        $request->setLaravelSession($session);

        $this->assertSame([
            ['2fa-min:42', 5, 60],
            ['2fa-hour:42', 20, 3600],
        ], $this->limits('two-factor', $request));
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}> key, max attempts and decay seconds per limit
     */
    private function limits(string $name, Request $request): array
    {
        $limiter = RateLimiter::limiter($name);
        $this->assertNotNull($limiter, $name);

        return array_map(function (Limit $limit): array {
            $this->assertNotNull($limit->responseCallback, 'Every limit logs its lockouts.');

            return [$limit->key, $limit->maxAttempts, $limit->decaySeconds];
        }, $limiter($request));
    }
}
