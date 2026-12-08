<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Support\SecurityLog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 6 (task 5 follow-up): a POST /two-factor-challenge without a pending sign-in (no session,
 * or no `login.id` in it) is counted per client IP, so such requests do not all share one bucket
 * (2.10, 10.4).
 */
final class TwoFactorLimiterFallbackTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private const OTHER_IP = '198.51.100.44';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    #[Group('req-2.10')]
    #[Group('req-10.4')]
    public function test_2_10_without_a_pending_sign_in_the_limits_are_keyed_by_ip(): void
    {
        $sessionless = Request::create('/two-factor-challenge', 'POST', server: ['REMOTE_ADDR' => self::IP]);
        $this->assertSame([['2fa-min:ip:'.self::IP, 5, 60], ['2fa-hour:ip:'.self::IP, 20, 3600]], $this->limits($sessionless));

        $withoutLoginId = Request::create('/two-factor-challenge', 'POST', server: ['REMOTE_ADDR' => self::OTHER_IP]);
        $withoutLoginId->setLaravelSession($this->app['session']->driver());
        $this->assertSame([['2fa-min:ip:'.self::OTHER_IP, 5, 60], ['2fa-hour:ip:'.self::OTHER_IP, 20, 3600]], $this->limits($withoutLoginId));

        // A pending sign-in keeps its per-account keys (task 5).
        $pending = Request::create('/two-factor-challenge', 'POST', server: ['REMOTE_ADDR' => self::IP]);
        $session = $this->app['session']->driver();
        $session->put('login.id', 42);
        $pending->setLaravelSession($session);
        $this->assertSame([['2fa-min:42', 5, 60], ['2fa-hour:42', 20, 3600]], $this->limits($pending));
    }

    #[Group('req-2.10')]
    #[Group('req-nfr11')]
    public function test_2_10_sixth_challenge_without_a_pending_sign_in_from_one_ip_gets_429_and_other_ips_do_not(): void
    {
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->freshBrowser();
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->post('/two-factor-challenge', ['code' => '123456'])
                ->assertRedirect('/two-factor-challenge');
        }

        $this->freshBrowser();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/two-factor-challenge', ['code' => '123456'])
            ->assertStatus(429);

        $records = $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertNull($records[0]->context['user_id']);
        $this->assertSame(self::IP, $records[0]->context['ip']);

        // Another client IP has its own counter.
        $this->freshBrowser();
        $this->withServerVariables(['REMOTE_ADDR' => self::OTHER_IP])
            ->post('/two-factor-challenge', ['code' => '123456'])
            ->assertRedirect('/two-factor-challenge');
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}> key, max attempts and decay seconds per limit
     */
    private function limits(Request $request): array
    {
        $limiter = RateLimiter::limiter('two-factor');
        $this->assertNotNull($limiter);

        return array_map(static fn (Limit $limit): array => [$limit->key, $limit->maxAttempts, $limit->decaySeconds], $limiter($request));
    }
}
