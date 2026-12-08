<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Validated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirements 1.7 and 10.5: the sign-in limits, 5 per minute for one email address and client IP
 * pair and 20 per minute for one client IP (task 11b; design TS4 and "Traceability table" rows
 * 1.7, 10.5).
 *
 * "Without checking the password" is proven two ways, each with a positive control in the same
 * test: no authentication event fires for the refused request, and the hasher is never asked to
 * check a password (CountingHasher), while the earlier, counted attempts did both. The refused
 * request always carries the CORRECT password, so a request that got through would sign in.
 *
 * Time is frozen, so every attempt falls into one window; travel() moves past it (TS4). Every
 * attempt comes from a fresh browser with an explicit client IP.
 */
final class SignInThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '198.51.100.1';

    private const OTHER_IP = '198.51.100.2';

    private const PASSWORD = 'violet-anchor-47-maple';

    private const FAILED = 'These credentials do not match our records.';

    /** Every event a password check can lead to: Fortify's credential check, the guard's attempt, a sign-in, a 2FA challenge. */
    private const AUTH_EVENTS = [
        Attempting::class,
        Validated::class,
        Failed::class,
        Login::class,
        Authenticated::class,
        TwoFactorAuthenticationChallenged::class,
    ];

    /** @var list<class-string> authentication events seen since the last clearRecords() */
    private array $authEvents = [];

    private CountingHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');

        Event::listen(self::AUTH_EVENTS, function (object $event): void {
            $this->authEvents[] = $event::class;
        });
    }

    #[Group('req-1.7')]
    public function test_1_7_sixth_attempt_refused_without_checking_password(): void
    {
        $alice = User::factory()->create(['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $this->hasher = CountingHasher::install($this->app);

        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('alice@example.com', 'wrong-password-'.$i)
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => self::FAILED]);
        }

        // Control: each of the 5 counted attempts checked the password and fired Failed.
        $this->assertSame(5, $this->hasher->checks, 'Control: the 5 attempts were checked.');
        $this->assertSame(5, $this->countEvents(Failed::class), 'Control: the listener sees each failure.');
        $this->assertGuest();

        $this->clearRecords();
        $this->attempt('alice@example.com', self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->assertGuest();
        $this->assertSame([], $this->authEvents, 'No authentication event: the password was not checked.');
        $this->assertSame(0, $this->hasher->checks, 'The hasher was not asked: the password was not checked.');

        // The correct password still works for alice elsewhere, so the 429 above was the limit.
        $this->attempt('alice@example.com', self::PASSWORD, self::OTHER_IP)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($alice);
    }

    /** The 5th attempt is still checked, and a successful attempt counts towards the limit too. */
    #[Group('req-1.7')]
    public function test_1_7_fifth_attempt_still_checked_and_every_attempt_counts(): void
    {
        $alice = User::factory()->create(['email' => 'alice@example.com', 'password' => self::PASSWORD]);

        for ($i = 1; $i <= 4; $i++) {
            $this->attempt('alice@example.com', 'wrong-password-'.$i)->assertRedirect(route('login'));
        }

        $this->attempt('alice@example.com', self::PASSWORD)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($alice);

        $this->hasher = CountingHasher::install($this->app);
        $this->clearRecords();
        $this->attempt('alice@example.com', self::PASSWORD)->assertStatus(429)->assertHeader('X-RateLimit-Limit', '5');
        $this->assertGuest();
        $this->assertSame([], $this->authEvents);
        $this->assertSame(0, $this->hasher->checks);
    }

    #[Group('req-1.7')]
    public function test_1_7_limit_is_per_email_and_ip_pair(): void
    {
        $alice = User::factory()->create(['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $bob = User::factory()->create(['email' => 'bob@example.com', 'password' => self::PASSWORD]);
        $this->lockOut('alice@example.com', self::IP);
        $this->hasher = CountingHasher::install($this->app);

        // The same pair written differently, or behind a forged proxy header, is still refused:
        // the email is compared lower-cased and trimmed, and no proxy is trusted.
        $samePair = [
            'upper case' => ['ALICE@EXAMPLE.COM', []],
            'mixed case' => ['Alice@Example.com', []],
            'surrounding spaces' => ['  alice@example.com  ', []],
            'forged X-Forwarded-For' => ['alice@example.com', ['X-Forwarded-For' => self::OTHER_IP]],
            'forged Forwarded' => ['alice@example.com', ['Forwarded' => 'for='.self::OTHER_IP]],
        ];

        foreach ($samePair as $label => [$email, $headers]) {
            $this->clearRecords();
            $response = $this->attempt($email, self::PASSWORD, self::IP, $headers);

            $this->assertSame(429, $response->getStatusCode(), "{$label}: refused.");
            $this->assertGuest();
            $this->assertSame([], $this->authEvents, "{$label}: no authentication event.");
            $this->assertSame(0, $this->hasher->checks, "{$label}: the password was not checked.");
        }

        // Another IP for the same email, and another email from the same IP, still sign in.
        $this->attempt('alice@example.com', self::PASSWORD, self::OTHER_IP)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($alice);

        $this->attempt('bob@example.com', self::PASSWORD, self::IP)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($bob);

        $this->assertGreaterThan(0, $this->hasher->checks, 'Control: the hasher counts the checks of the allowed sign-ins.');
    }

    #[Group('req-1.7')]
    public function test_1_7_allowed_again_after_one_minute(): void
    {
        $alice = User::factory()->create(['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $this->lockOut('alice@example.com', self::IP);

        $this->travel(59)->seconds();
        $this->attempt('alice@example.com', self::PASSWORD)->assertStatus(429);
        $this->assertGuest();

        $this->travel(2)->seconds();
        $this->attempt('alice@example.com', self::PASSWORD)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($alice);
    }

    /**
     * 20 attempts from one IP, each for a different email address, so no pair comes near its own
     * limit of 5. The 21st is for an address with no attempt at all, with the correct password:
     * only the per-IP limit can refuse it.
     */
    #[Group('req-10.5')]
    public function test_10_5_per_ip_cap_across_emails(): void
    {
        $carol = User::factory()->create(['email' => 'carol@example.com', 'password' => self::PASSWORD]);
        $this->hasher = CountingHasher::install($this->app);

        for ($i = 1; $i <= 20; $i++) {
            $this->attempt(sprintf('visitor%02d@example.com', $i), 'wrong-password')
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => self::FAILED]);
        }

        // Control: all 20 were processed, the 20th included.
        $this->assertSame(20, $this->countEvents(Failed::class), 'Control: 20 attempts reached the credential check.');
        $this->assertGuest();

        $this->clearRecords();
        $this->attempt('carol@example.com', self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '20')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->assertGuest();
        $this->assertSame([], $this->authEvents, 'No authentication event: the password was not checked.');
        $this->assertSame(0, $this->hasher->checks, 'The hasher was not asked: the password was not checked.');

        // Another client IP is not affected; the hasher counts its checks (control).
        $this->attempt('carol@example.com', self::PASSWORD, self::OTHER_IP)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($carol);
        $this->assertGreaterThan(0, $this->hasher->checks, 'Control: the hasher counts the checks of an allowed sign-in.');

        // Still refused at +59 s, for yet another address; allowed once the minute has passed.
        $this->travel(59)->seconds();
        $this->attempt('dave@example.com', 'wrong-password')->assertStatus(429)->assertHeader('X-RateLimit-Limit', '20');
        $this->attempt('carol@example.com', self::PASSWORD)->assertStatus(429);
        $this->assertGuest();

        $this->travel(2)->seconds();
        $this->attempt('carol@example.com', self::PASSWORD)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($carol);
    }

    /** Five failed attempts for the pair, then the 6th is refused. */
    private function lockOut(string $email, string $ip): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt($email, 'wrong-password-'.$i, $ip)->assertRedirect(route('login'));
        }

        $this->attempt($email, self::PASSWORD, $ip)->assertStatus(429);
        $this->assertGuest();
    }

    /**
     * POST /login from a fresh browser with the given client IP and only the given extra headers.
     *
     * @param  array<string, string>  $headers
     */
    private function attempt(string $email, string $password, string $ip = self::IP, array $headers = []): TestResponse
    {
        $this->freshBrowser();

        return $this->flushHeaders()
            ->from(route('login'))
            ->withHeaders($headers)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('login.store'), ['email' => $email, 'password' => $password]);
    }

    private function clearRecords(): void
    {
        $this->authEvents = [];

        if (isset($this->hasher)) {
            $this->hasher->checks = 0;
        }
    }

    private function countEvents(string $class): int
    {
        return count(array_keys($this->authEvents, $class, true));
    }
}
