<?php

namespace Tests\Feature\PoolChangeSmoke;

use App\Models\Miner;
use App\Models\User;
use App\Support\SecurityLog;
use Database\Factories\MinerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 9: the `pool-change` limiter (4.8, NFR-5, TH19; design TS4). 5 requests per minute per
 * signed-in user; every request to the endpoint counts, whatever its outcome; a refused request
 * gets 429 with Retry-After, changes nothing and is logged. All requests share one frozen instant,
 * and travel() moves past the window.
 */
final class PoolChangeRateLimitTest extends TestCase
{
    use InteractsWithPoolChanges;
    use RefreshDatabase;

    private const CHANGED = 'Pool URL changed.';

    private const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    private const TOKEN = 'minertest-csrf-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    }

    #[Group('req-4.8')]
    #[Group('req-6.3')]
    #[Group('req-nfr5')]
    public function test_4_8_sixth_request_in_a_minute_gets_429_and_changes_nothing(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(0)]);
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl($i))
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', self::CHANGED);
        }

        $this->assertSame(5, $this->auditCount());
        $this->assertSame([], $logs->records('security'), 'Nothing refused yet.');

        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(6))
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertSeeText('Too many pool changes. Wait 60 seconds and try again.');

        $this->assertSame(MinerFactory::poolUrl(5), $this->rawPoolUrl($miner), 'No change.');
        $this->assertSame(5, $this->auditCount(), 'No audit entry (6.3).');

        // NFR-5: exactly one record for the refusal, with IDs and codes only.
        $records = $logs->recordsWithMessage('security', SecurityLog::POOL_CHANGE_RATE_LIMITED);
        $this->assertCount(1, $records);
        $this->assertSame([
            'event' => 'pool_change.rate_limited',
            'user_id' => $owner->id,
            'ip' => self::CLIENT_IP,
            'route' => 'miners.pool-url.update',
            'method' => 'PATCH',
            'reason' => 'too_many_attempts',
        ], $records[0]->context);
        $this->assertCount(1, $logs->records('security'), 'No other security record.');
        $logs->assertNothingContains(MinerFactory::poolUrl(6));

        // The same refusal for a JSON request, logged too.
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(6), json: true)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertExactJson(['message' => 'Too Many Attempts.']);
        $this->assertCount(2, $logs->recordsWithMessage('security', SecurityLog::POOL_CHANGE_RATE_LIMITED));

        // Still refused at +59 s; allowed once the minute has passed.
        $this->travel(59)->seconds();
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(6))
            ->assertStatus(429)
            ->assertHeader('Retry-After', '1')
            ->assertSeeText('Too many pool changes. Wait 1 second and try again.');
        $this->assertSame(MinerFactory::poolUrl(5), $this->rawPoolUrl($miner));

        $this->travel(2)->seconds();
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(6))
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame(MinerFactory::poolUrl(6), $this->rawPoolUrl($miner));
        $this->assertSame(6, $this->auditCount());
    }

    /** TS4 4.8 (b): an invalid URL, an unchanged URL, two 404s and a valid change all count. */
    #[Group('req-4.8')]
    #[Group('req-6.3')]
    public function test_4_8_every_request_counts_whatever_its_outcome(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(0)]);
        $othersMiner = Miner::factory()->for($other)->create(['pool_url' => MinerFactory::poolUrl(100)]);
        $othersBefore = $this->rawMiner($othersMiner);

        $this->changePoolUrl($owner, $miner, 'http://pool.example.com:3333')->assertSessionHasErrors('pool_url');
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(0))->assertSessionHas('status', self::UNCHANGED);
        $this->changePoolUrl($owner, $othersMiner, MinerFactory::poolUrl(101))->assertNotFound();
        $this->changePoolUrl($owner, $othersMiner->id + 1000, MinerFactory::poolUrl(101))->assertNotFound();
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(1))->assertSessionHas('status', self::CHANGED);

        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2))->assertStatus(429)->assertHeader('Retry-After', '60');

        $this->assertSame(MinerFactory::poolUrl(1), $this->rawPoolUrl($miner));
        $this->assertSame($othersBefore, $this->rawMiner($othersMiner));
        $this->assertSame(1, $this->auditCount());
    }

    /**
     * The brief's case: 5 requests for another user's miner (each a 404) use up the limit, so the
     * user's own miner is refused next. The limit is per user: not per IP, and other users are
     * not affected.
     */
    #[Group('req-4.8')]
    #[Group('req-4.3')]
    #[Group('req-6.3')]
    #[Group('req-nfr5')]
    public function test_4_8_requests_for_another_users_miner_count_and_the_limit_is_per_user(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $aliceMiner = Miner::factory()->for($alice)->create(['pool_url' => MinerFactory::poolUrl(0)]);
        $bobMiner = Miner::factory()->for($bob)->create(['pool_url' => MinerFactory::poolUrl(100)]);
        $logs = LogCapture::start(['security']);

        for ($i = 1; $i <= 5; $i++) {
            $this->changePoolUrl($alice, $bobMiner, MinerFactory::poolUrl(101))->assertNotFound();
        }

        $this->assertCount(5, $logs->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED));

        // Alice's own miner is refused now, from her address and from another one.
        $this->changePoolUrl($alice, $aliceMiner, MinerFactory::poolUrl(1))->assertStatus(429);
        $this->changePoolUrl($alice, $aliceMiner, MinerFactory::poolUrl(1), ip: '198.51.100.2')->assertStatus(429);

        $this->assertSame(MinerFactory::poolUrl(0), $this->rawPoolUrl($aliceMiner));
        $this->assertSame(MinerFactory::poolUrl(100), $this->rawPoolUrl($bobMiner));
        $this->assertSame(0, $this->auditCount());

        $limited = $logs->recordsWithMessage('security', SecurityLog::POOL_CHANGE_RATE_LIMITED);
        $this->assertCount(2, $limited);
        $this->assertSame([$alice->id, $alice->id], array_map(static fn ($record) => $record->context['user_id'], $limited));
        $this->assertSame([self::CLIENT_IP, '198.51.100.2'], array_map(static fn ($record) => $record->context['ip'], $limited));

        // Bob is not affected, even from Alice's address.
        $this->changePoolUrl($bob, $bobMiner, MinerFactory::poolUrl(102))->assertSessionHas('status', self::CHANGED);
        $this->assertSame(MinerFactory::poolUrl(102), $this->rawPoolUrl($bobMiner));

        // After the minute, Alice can change her miner again.
        $this->travel(61)->seconds();
        $this->changePoolUrl($alice, $aliceMiner, MinerFactory::poolUrl(1))->assertSessionHas('status', self::CHANGED);
        $this->assertSame(MinerFactory::poolUrl(1), $this->rawPoolUrl($aliceMiner));
        $this->assertSame(2, $this->auditCount());
    }

    /**
     * 4.8's last sentence: requests refused for a missing or wrong CSRF token, or sent by a guest,
     * cannot be tied to a user and are not counted. CSRF checking is switched back on here.
     */
    #[Group('req-4.8')]
    #[Group('req-4.4')]
    public function test_4_8_requests_refused_for_a_bad_csrf_token_or_no_sign_in_are_not_counted(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(0)]);
        $url = route('miners.pool-url.update', $miner);

        $this->withRealCsrfProtection();
        $logs = LogCapture::start(['security']);
        $this->withSession(['_token' => self::TOKEN])->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);

        // A guest, with a valid token: sent to sign in.
        for ($i = 1; $i <= 6; $i++) {
            $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => MinerFactory::poolUrl($i)])->assertRedirect(route('login'));
        }

        // The owner, without a token or with a wrong one: 419.
        $this->actingAs($owner);

        for ($i = 1; $i <= 6; $i++) {
            $this->patch($url, ['pool_url' => MinerFactory::poolUrl($i)] + ($i % 2 === 0 ? ['_token' => 'wrong-token'] : []))->assertStatus(419);
        }

        $this->assertSame(MinerFactory::poolUrl(0), $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());
        $this->assertSame(0, RateLimiter::attempts($this->limiterKey($owner)), 'Nothing was counted for the user.');
        $this->assertSame(0, RateLimiter::attempts(md5('pool-change'.'pool-change-ip:'.self::CLIENT_IP)), 'Nor for the address.');
        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::POOL_CHANGE_RATE_LIMITED));

        // All 5 requests of the minute are still there.
        for ($i = 1; $i <= 5; $i++) {
            $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => MinerFactory::poolUrl($i)])
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', self::CHANGED);
        }

        $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => MinerFactory::poolUrl(6)])->assertStatus(429);
        $this->assertSame(MinerFactory::poolUrl(5), $this->rawPoolUrl($miner));
        $this->assertSame(5, $this->auditCount());
    }

    /** Design "Limiters and password policy": 5 per minute, keyed by user ID only, with a logging response. */
    #[Group('req-4.8')]
    public function test_4_8_the_limiter_is_5_per_minute_keyed_by_user_id(): void
    {
        $user = User::factory()->create();
        $request = Request::create('/miners/1/pool-url', 'PATCH', server: ['REMOTE_ADDR' => self::CLIENT_IP]);
        $request->setUserResolver(fn () => $user);

        $limits = Collection::wrap(RateLimiter::limiter('pool-change')($request))->all();

        $this->assertCount(1, $limits);
        $this->assertSame(['pool-change:'.$user->id, 5, 60], [$limits[0]->key, $limits[0]->maxAttempts, $limits[0]->decaySeconds]);
        $this->assertNotNull($limits[0]->responseCallback, 'Refusals are logged.');
    }

    /** The key ThrottleRequests uses for a named limit: md5(limiter name . limit key) (TS8 5d). */
    private function limiterKey(User $user): string
    {
        return md5('pool-change'.'pool-change:'.$user->id);
    }
}
