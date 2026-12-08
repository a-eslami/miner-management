<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 4.8: at most 5 pool change requests per user per minute (task 13b; design "Testing
 * strategy" TS4 4.8 (a)-(d), "Traceability table" row 4.8, ADR-11, "TS8 confirmations" 6 and 7).
 *
 * Every request of a signed-in user to the endpoint counts, whatever its outcome; the 6th in a
 * minute, and every one after it, gets 429 with Retry-After and changes nothing. Requests refused
 * for a missing or wrong CSRF token, and requests from visitors who are not signed in, are not
 * counted. Time is frozen, so all requests of a step share one instant; travel() moves on. The
 * security log entry for each 429 (NFR-5) is checked in SecurityEventLogTest.
 */
final class PoolChangeRateLimitTest extends TestCase
{
    use RefreshDatabase;

    /** RFC 5737. */
    private const CLIENT_IP = '203.0.113.41';

    private const OTHER_IP = '198.51.100.41';

    private const CHANGED = 'Pool URL changed.';

    private const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    private const TOO_MANY = 'Too many pool changes. Wait 60 seconds and try again.';

    private const TOKEN = 'rate-limit-test-csrf-token';

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');
        $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
    }

    /** TS4 (a): 5 valid changes, then a 6th valid one is refused; the 5th value stays. */
    #[Group('req-4.8')]
    public function test_4_8_sixth_request_gets_429_and_changes_nothing(): void
    {
        $owner = User::factory()->create();
        $miner = $this->minerOf($owner, 0);

        for ($i = 1; $i <= 5; $i++) {
            $this->changePoolUrl($owner, $miner, $this->url($i))
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', self::CHANGED);
            $this->assertSame($this->url($i), $this->rawPoolUrl($miner));
        }

        $this->changePoolUrl($owner, $miner, $this->url(6))
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertSeeText(self::TOO_MANY);

        $this->assertSame($this->url(5), $this->rawPoolUrl($miner), 'No change.');
        $this->assertSame(5, $this->auditCount());

        // A JSON client is refused the same way.
        $this->changePoolUrl($owner, $miner, $this->url(6), json: true)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60');

        $this->assertSame($this->url(5), $this->rawPoolUrl($miner));
        $this->assertSame(5, $this->auditCount());
    }

    /**
     * TS4 (b): an invalid URL, an unchanged URL, another user's miner (404), a missing miner (404)
     * and one valid change: 5 requests. The 6th, valid, is refused, and so is every other kind of
     * request in the same minute: the limit answers before the miner is looked up or validated.
     */
    #[Group('req-4.8')]
    public function test_4_8_failed_and_foreign_requests_count(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = $this->minerOf($owner, 0);
        $othersMiner = $this->minerOf($other, 100);
        $othersBefore = $this->rawMiner($othersMiner);
        $missingId = $othersMiner->id + 1000;

        $this->changePoolUrl($owner, $miner, 'http://pool-1.example.com:3333')->assertSessionHasErrors('pool_url');
        $this->changePoolUrl($owner, $miner, $this->url(0))->assertSessionHas('status', self::UNCHANGED);
        $this->changePoolUrl($owner, $othersMiner, $this->url(101))->assertNotFound();
        $this->changePoolUrl($owner, $missingId, $this->url(101))->assertNotFound();
        $this->changePoolUrl($owner, $miner, $this->url(1))->assertSessionHas('status', self::CHANGED);
        $this->assertSame($this->url(1), $this->rawPoolUrl($miner));

        $this->changePoolUrl($owner, $miner, $this->url(2))->assertStatus(429)->assertHeader('Retry-After', '60');

        // Every further request in the minute gets 429, whatever it would have got otherwise.
        $this->changePoolUrl($owner, $miner, 'http://pool-1.example.com:3333')->assertStatus(429);
        $this->changePoolUrl($owner, $othersMiner, $this->url(101))->assertStatus(429);
        $this->changePoolUrl($owner, $missingId, $this->url(101))->assertStatus(429);

        $this->assertSame($this->url(1), $this->rawPoolUrl($miner));
        $this->assertSame($othersBefore, $this->rawMiner($othersMiner));
        $this->assertSame(1, $this->auditCount());
    }

    /**
     * Five requests with one kind of outcome each.
     *
     * @return array<string, array{string}>
     */
    public static function outcomes(): array
    {
        return [
            'invalid URL (field error)' => ['invalid'],
            'invalid URL from a JSON client (422)' => ['invalid-json'],
            'unchanged URL' => ['unchanged'],
            'another user\'s miner (404)' => ['foreign'],
            'missing miner (404)' => ['missing'],
        ];
    }

    /** Five requests that change nothing still use up the minute: the 6th, valid, is refused. */
    #[DataProvider('outcomes')]
    #[Group('req-4.8')]
    public function test_4_8_five_requests_that_change_nothing_use_up_the_minute(string $outcome): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = $this->minerOf($owner, 0);
        $othersMiner = $this->minerOf($other, 100);
        $othersBefore = $this->rawMiner($othersMiner);

        for ($i = 1; $i <= 5; $i++) {
            match ($outcome) {
                'invalid' => $this->changePoolUrl($owner, $miner, 'stratum+tcp://pool-1.example.com')->assertSessionHasErrors('pool_url'),
                'invalid-json' => $this->changePoolUrl($owner, $miner, 'stratum+tcp://pool-1.example.com', json: true)->assertStatus(422),
                'unchanged' => $this->changePoolUrl($owner, $miner, $this->url(0))->assertSessionHas('status', self::UNCHANGED),
                'foreign' => $this->changePoolUrl($owner, $othersMiner, $this->url(101))->assertNotFound(),
                'missing' => $this->changePoolUrl($owner, $othersMiner->id + 1000, $this->url(101))->assertNotFound(),
            };
        }

        $this->changePoolUrl($owner, $miner, $this->url(1))->assertStatus(429)->assertHeader('Retry-After', '60');

        $this->assertSame($this->url(0), $this->rawPoolUrl($miner));
        $this->assertSame($othersBefore, $this->rawMiner($othersMiner));
        $this->assertSame(0, $this->auditCount());
    }

    /**
     * TS4 (c) and (d): the limit belongs to the user. Alice is refused for any of her miners and
     * from another address; Bob, from Alice's address, is not affected. Alice is still refused at
     * +59 s and allowed again at +61 s.
     */
    #[Group('req-4.8')]
    public function test_4_8_limit_is_per_user_and_lifts_after_a_minute(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $aliceMiner = $this->minerOf($alice, 0);
        $aliceSecondMiner = $this->minerOf($alice, 50);
        $bobMiner = $this->minerOf($bob, 100);

        for ($i = 1; $i <= 5; $i++) {
            $this->changePoolUrl($alice, $aliceMiner, $this->url($i))->assertSessionHas('status', self::CHANGED);
        }

        $this->changePoolUrl($alice, $aliceMiner, $this->url(6))->assertStatus(429);
        $this->changePoolUrl($alice, $aliceSecondMiner, $this->url(51))->assertStatus(429);
        $this->changePoolUrl($alice, $aliceMiner, $this->url(6), ip: self::OTHER_IP)->assertStatus(429)->assertHeader('Retry-After', '60');

        // Bob, from the address Alice used: allowed.
        $this->changePoolUrl($bob, $bobMiner, $this->url(101))
            ->assertRedirect(route('miners.show', $bobMiner))
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame($this->url(101), $this->rawPoolUrl($bobMiner));

        // +59 s: Alice is still refused, and nothing changes.
        $this->travel(59)->seconds();
        $this->changePoolUrl($alice, $aliceMiner, $this->url(6))
            ->assertStatus(429)
            ->assertHeader('Retry-After', '1');
        $this->assertSame($this->url(5), $this->rawPoolUrl($aliceMiner));
        $this->assertSame($this->url(50), $this->rawPoolUrl($aliceSecondMiner));
        $this->assertSame(6, $this->auditCount(), 'Alice 5, Bob 1.');

        // +61 s: the minute has passed.
        $this->travel(2)->seconds();
        $this->changePoolUrl($alice, $aliceMiner, $this->url(6))
            ->assertRedirect(route('miners.show', $aliceMiner))
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame($this->url(6), $this->rawPoolUrl($aliceMiner));
        $this->assertSame(7, $this->auditCount());
    }

    /**
     * 4.8, last sentence: requests that cannot be tied to a user are not counted. With real CSRF
     * checking on, a visitor who is not signed in (with or without a token) is sent to sign in, and
     * the owner's requests without a token or with a wrong one get 419. None of them uses up the
     * owner's minute: afterwards the owner still has 5 changes, and the 6th is refused.
     */
    #[Group('req-4.8')]
    public function test_4_8_guest_and_bad_csrf_token_requests_are_not_counted(): void
    {
        $owner = User::factory()->create();
        $miner = $this->minerOf($owner, 0);
        $url = route('miners.pool-url.update', $miner);

        $this->withRealCsrfProtection();
        $this->withSession(['_token' => self::TOKEN]);

        for ($i = 1; $i <= 6; $i++) {
            $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => $this->url($i)])->assertRedirect(route('login'));
            $this->patch($url, ['pool_url' => $this->url($i)])->assertRedirect(route('login'));
        }

        $this->actingAs($owner);

        for ($i = 1; $i <= 6; $i++) {
            $this->patch($url, ['pool_url' => $this->url($i)])->assertStatus(419);
            $this->patch($url, ['_token' => 'wrong-token', 'pool_url' => $this->url($i)])->assertStatus(419);
        }

        $this->assertSame($this->url(0), $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());

        for ($i = 1; $i <= 5; $i++) {
            $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => $this->url($i)])
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', self::CHANGED);
        }

        $this->patch($url, ['_token' => self::TOKEN, 'pool_url' => $this->url(6)])
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60');

        $this->assertSame($this->url(5), $this->rawPoolUrl($miner));
        $this->assertSame(5, $this->auditCount());
    }

    /** A canonical pool URL on a reserved host: stratum+tcp://pool-<n>.example.com:3333. */
    private function url(int $n): string
    {
        return 'stratum+tcp://pool-'.$n.'.example.com:3333';
    }

    private function minerOf(User $owner, int $pool): Miner
    {
        return Miner::factory()->for($owner)->create(['pool_url' => $this->url($pool)]);
    }

    /**
     * PATCH miners.pool-url.update as $user, from the miner page, from address $ip.
     *
     * @param  Miner|int  $miner  a miner, or an ID that has none
     */
    private function changePoolUrl(User $user, Miner|int $miner, mixed $poolUrl, bool $json = false, string $ip = self::CLIENT_IP): TestResponse
    {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from(route('miners.show', $miner));

        $data = ['pool_url' => $poolUrl];

        try {
            return $json
                ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
                : $this->patch(route('miners.pool-url.update', $miner), $data);
        } finally {
            $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
        }
    }

    private function rawPoolUrl(Miner $miner): mixed
    {
        return DB::table('miners')->where('id', $miner->id)->value('pool_url');
    }

    /** @return array<string, mixed> the miner's row as stored */
    private function rawMiner(Miner $miner): array
    {
        return (array) DB::table('miners')->where('id', $miner->id)->first();
    }

    private function auditCount(): int
    {
        return DB::table('pool_change_logs')->count();
    }
}
