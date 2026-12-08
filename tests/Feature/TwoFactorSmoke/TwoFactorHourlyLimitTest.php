<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task F2 (gate 2 M2, 10.4): the hourly 2FA limit (`2fa-hour`, 20 per hour per account) counts
 * only FAILED challenges, so an account that signs in successfully many times an hour is never
 * locked out by it. The per-minute limit (`2fa-min`, 2.10) still counts every attempt.
 *
 * Each challenge comes from a fresh browser holding only the pending sign-in Fortify stores after
 * a correct password. Carbon is frozen; the fixed-clock TOTP engine moves one step for each valid
 * code, so the replay guard accepts every one.
 */
final class TwoFactorHourlyLimitTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private const CHALLENGE = '/two-factor-challenge';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
        $this->freezeTime();
        $this->travelTo(self::START);
    }

    #[Group('req-10.4')]
    #[Group('req-2.10')]
    public function test_10_4_successful_sign_ins_do_not_use_up_the_hourly_limit_and_the_21st_failure_is_refused(): void
    {
        $user = $this->createUserWithTwoFactor();
        $invalid = Totp::invalidCode($user);
        $logs = LogCapture::start();

        // 15 wrong codes over 3 minutes, 5 a minute (the per-minute limit allows exactly 5).
        for ($minute = 0; $minute < 3; $minute++) {
            for ($i = 0; $i < 5; $i++) {
                $this->challengeAs($user, $invalid)->assertRedirect(self::CHALLENGE)->assertSessionHasErrors('code');
            }
            $this->travel(61)->seconds();
        }

        // 6 successful sign-ins over 2 minutes, 3 a minute.
        for ($minute = 0; $minute < 2; $minute++) {
            for ($i = 0; $i < 3; $i++) {
                $this->engine->advance();
                $this->challengeAs($user, Totp::code($user, $this->engine))->assertRedirect('/miners');
                $this->assertAuthenticatedAs($user);
            }
            $this->travel(61)->seconds();
        }

        // 21 attempts so far in the hour, 15 of them failed: the next 5 wrong codes are still
        // checked (failures 16 to 20).
        for ($i = 0; $i < 5; $i++) {
            $this->challengeAs($user, $invalid)->assertRedirect(self::CHALLENGE)->assertSessionHasErrors('code');
        }
        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT), 'No lockout after 6 sign-ins and 20 failures.');

        // After the 20th failure, the next attempt, in a fresh minute and with a VALID code, is
        // refused by the hourly limit.
        $this->travel(61)->seconds();
        $this->engine->advance();
        $this->challengeAs($user, Totp::code($user, $this->engine))
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '20');
        $this->assertGuest();
        $this->assertCount(1, $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_LOCKED_OUT));
    }

    /** POST /two-factor-challenge from a fresh browser holding only the user's pending sign-in. */
    private function challengeAs(User $user, string $code): TestResponse
    {
        $this->freshBrowser();

        return $this->withPendingTwoFactorLogin($user)->challenge(['code' => $code]);
    }
}
