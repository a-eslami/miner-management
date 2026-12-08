<?php

namespace Tests\Feature\AuthSmoke;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * Task 5: the `two-factor` limiter on POST /two-factor-challenge (2.10, 10.4) and its lockout log
 * entries (NFR-11).
 *
 * Each challenge comes from a fresh browser holding only the pending sign-in that Fortify stores
 * after a correct password (withPendingTwoFactorLogin()). Users get confirmed 2FA through Fortify's
 * own enable action (enableTwoFactorFor()), before log capture and event listening start. Codes come
 * from the fixed-clock engine, which Carbon's travel() does not move, so a code stays valid while
 * the limiter windows pass (Tests\Support\TwoFactorHelpers).
 */
final class TwoFactorRateLimitTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const IP = '203.0.113.7';

    private const START = '2026-12-07 10:00:00 UTC';

    /** @var list<class-string> */
    private array $codeEvents = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->useFixedTwoFactorClock(self::START);
    }

    #[Group('req-2.10')]
    #[Group('req-nfr11')]
    public function test_2_10_sixth_challenge_in_a_minute_gets_429_without_checking_the_code(): void
    {
        $user = $this->enableTwoFactorFor(User::factory()->create());
        $other = $this->enableTwoFactorFor(User::factory()->create());
        $invalid = Totp::invalidCode($user);
        $valid = Totp::code($user);
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->challenge($user, $invalid)
                ->assertRedirect('/two-factor-challenge')
                ->assertSessionHasErrors('code');
        }

        // The 6th has a VALID code: it is refused before the code is checked.
        $this->listenForCodeEvents();
        $this->challenge($user, $valid)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertSeeText('Too many attempts. Try again in 60 seconds.');
        $this->assertGuest();
        $this->assertSame([], $this->codeEvents, 'The code was not checked.');

        $records = $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertSame([
            'event' => 'auth.two_factor_locked_out',
            'user_id' => $user->id,
            'ip' => self::IP,
            'route' => 'two-factor.login.store',
            'method' => 'POST',
            'reason' => 'too_many_attempts',
        ], $records[0]->context);
        $logs->assertNothingContains($valid, $invalid, Totp::secret($user));

        // Another user's pending sign-in has its own counter.
        $this->challenge($other, Totp::invalidCode($other))->assertRedirect('/two-factor-challenge');

        // Still refused at +59 s; at +61 s the same valid code signs in, so it was never used.
        $this->travel(59)->seconds();
        $this->challenge($user, $valid)->assertStatus(429);

        $this->travel(2)->seconds();
        $this->challenge($user, $valid)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    #[Group('req-10.4')]
    #[Group('req-nfr11')]
    public function test_10_4_twenty_first_challenge_in_an_hour_gets_429_while_under_the_minute_limit(): void
    {
        $user = $this->enableTwoFactorFor(User::factory()->create());
        $invalid = Totp::invalidCode($user);
        $valid = Totp::code($user);
        $logs = LogCapture::start();

        // 20 invalid codes over 5 minutes, 4 a minute: the per-minute limit never refuses one.
        for ($minute = 0; $minute < 5; $minute++) {
            for ($i = 0; $i < 4; $i++) {
                $this->challenge($user, $invalid)
                    ->assertRedirect('/two-factor-challenge')
                    ->assertSessionHasErrors('code');
            }

            $this->travel(61)->seconds();
        }

        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT), 'No lockout yet.');

        // The 21st, in a fresh minute and with a valid code, is refused by the hourly limit.
        $this->listenForCodeEvents();
        $response = $this->challenge($user, $valid)->assertStatus(429)->assertHeader('X-RateLimit-Limit', '20');
        $this->assertSame(3600 - 5 * 61, (int) $response->headers->get('Retry-After'), 'Refused until the hour has passed.');
        $this->assertGuest();
        $this->assertSame([], $this->codeEvents, 'The code was not checked.');

        $records = $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertSame($user->id, $records[0]->context['user_id']);

        // Still refused just before the hour ends; allowed after it.
        $this->travelTo('2026-12-07 10:59:59 UTC');
        $this->challenge($user, $valid)->assertStatus(429);

        $this->travelTo('2026-12-07 11:00:01 UTC');
        $this->challenge($user, $valid)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /** A fresh browser holding only the pending sign-in that Fortify stores after the password. */
    private function challenge(User $user, string $code): TestResponse
    {
        $this->freshBrowser();

        return $this->withPendingTwoFactorLogin($user)->postTwoFactorChallenge(['code' => $code], self::IP);
    }

    private function listenForCodeEvents(): void
    {
        $this->codeEvents = [];

        Event::listen(
            [TwoFactorAuthenticationFailed::class, ValidTwoFactorAuthenticationCodeProvided::class, Login::class],
            function (object $event): void {
                $this->codeEvents[] = $event::class;
            },
        );
    }
}
