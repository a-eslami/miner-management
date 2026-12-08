<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * The challenge limits: 5 attempts a minute for one pending sign-in (2.10) and 20 a hour for one
 * account (10.4). A refused attempt gets 429 before the code is checked. Design TS4 "2.10" and the
 * traceability rows 2.10 and 10.4 (task 12b).
 *
 * "Before the code is checked" is proven three ways for every refused attempt, each with a positive
 * control in the same test: the refused request carries a VALID code (so a request that got through
 * would sign in); none of the events of a checked code fires (TwoFactorAuthenticationFailed,
 * ValidTwoFactorAuthenticationCodeProvided, Login, RecoveryCodeReplaced), while each counted attempt
 * fired TwoFactorAuthenticationFailed; and the replay guard recorded no step for the secret, so the
 * provider never accepted the code.
 *
 * Carbon is frozen and moved with travel() for the limiter windows; the TOTP engine stays at one
 * step, so the valid code stays valid throughout (TS4, TS8 6).
 */
final class ChallengeLimitTest extends TestCase
{
    use InspectsSecondFactor;
    use RefreshDatabase;
    use TwoFactorScenarios;

    private const OTHER_IP = '198.51.100.23';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
        $this->recordSecondFactorEvents();
    }

    #[Group('req-2.10')]
    public function test_2_10_sixth_challenge_attempt_refused_until_minute_passes(): void
    {
        $user = $this->createUserWithTwoFactor();
        $other = $this->createUserWithTwoFactor('lena@example.com');
        $secret = $this->useFixedSecret($user, 21);
        $this->useFixedSecret($other, 22);
        $invalid = Totp::invalidCode($user);
        $valid = Totp::code($user);

        // One pending sign-in, from the real password step.
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        $this->forgetSecondFactorEvents();
        for ($i = 1; $i <= 5; $i++) {
            $this->postTwoFactorChallenge(['code' => $invalid])
                ->assertRedirect(self::CHALLENGE)
                ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        }
        $this->assertSame(array_fill(0, 5, TwoFactorAuthenticationFailed::class), $this->secondFactorEvents, 'Control: all 5 were checked.');

        // The 6th, in the same minute, with the VALID code: 429, and the code is not checked.
        $this->assertRefusedUnchecked($user, $secret, $valid, 'code', '5')->assertHeader('Retry-After', '60');
        $this->assertSame($user->id, session('login.id'), 'The sign-in is still pending.');

        // The limit belongs to the pending sign-in, not to the client address.
        $this->assertRefusedUnchecked($user, $secret, $valid, 'code', '5', self::OTHER_IP);
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);

        // Another user's pending sign-in, from the same address, is unaffected.
        $this->freshBrowser();
        $this->startTwoFactorLogin($other, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['code' => Totp::invalidCode($other)])
            ->assertRedirect(self::CHALLENGE)
            ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        $this->postTwoFactorChallenge(['code' => Totp::code($other)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($other);
        $this->post('/logout');

        // Back to the first pending sign-in (the session state Fortify keeps for it: login.id).
        $this->freshBrowser();
        $this->withPendingTwoFactorLogin($user);

        // At +59 s, still refused.
        $this->travel(59)->seconds();
        $this->assertRefusedUnchecked($user, $secret, $valid, 'code', '5');

        // At +61 s the minute has passed: the same valid code signs in, so it was never used.
        $this->travel(2)->seconds();
        $this->postTwoFactorChallenge(['code' => $valid])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($this->engine->step(), $this->storedStep($secret));
    }

    /** The 5th attempt in the minute is still checked: a valid code then signs in. */
    #[Group('req-2.10')]
    public function test_2_10_fifth_attempt_in_the_minute_is_still_checked(): void
    {
        $user = $this->createUserWithTwoFactor();
        $this->useFixedSecret($user, 23);
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        for ($i = 1; $i <= 4; $i++) {
            $this->postTwoFactorChallenge(['code' => Totp::invalidCode($user)])->assertSessionHasErrors('code');
        }

        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Recovery code attempts count towards the same limit as TOTP codes, and a refused request with
     * a valid recovery code does not consume it.
     */
    #[Group('req-2.10')]
    public function test_2_10_recovery_code_attempts_count_and_the_refused_code_is_not_consumed(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 24);
        $codes = $this->recoveryCodesAtRest($user);
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        // 3 invalid TOTP codes and 2 unknown recovery codes.
        $attempts = [
            ['code', Totp::invalidCode($user)],
            ['recovery_code', 'aaaaaaaaaa-bbbbbbbbbb'],
            ['code', Totp::invalidCode($user)],
            ['recovery_code', 'cccccccccc-dddddddddd'],
            ['code', Totp::invalidCode($user)],
        ];

        $this->forgetSecondFactorEvents();
        foreach ($attempts as [$field, $value]) {
            $this->postTwoFactorChallenge([$field => $value])->assertRedirect(self::CHALLENGE)->assertSessionHasErrors($field);
        }
        $this->assertSame(array_fill(0, 5, TwoFactorAuthenticationFailed::class), $this->secondFactorEvents, 'Control: all 5 were checked.');

        // The 6th carries a valid recovery code: refused unchecked, and the code is still there.
        $this->assertRefusedUnchecked($user, $secret, $codes[0], 'recovery_code', '5');
        $this->assertSame($codes, $this->recoveryCodesAtRest($user), 'Nothing was consumed.');

        // Control: after the minute the same recovery code signs in and is consumed.
        $this->travel(61)->seconds();
        $this->postTwoFactorChallenge(['recovery_code' => $codes[0]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains($codes[0], $this->recoveryCodesAtRest($user));
    }

    /**
     * 20 invalid codes spread over the hour, never more than 4 in a minute, so the per-minute limit
     * never refuses one. The 21st, with a valid code and in a fresh minute, is refused by the
     * hourly limit without being checked; still refused late in the hour; allowed after it.
     */
    #[Group('req-10.4')]
    public function test_10_4_hourly_cap_of_20_invalid_codes(): void
    {
        $user = $this->createUserWithTwoFactor();
        $other = $this->createUserWithTwoFactor('lena@example.com');
        $secret = $this->useFixedSecret($user, 25);
        $this->useFixedSecret($other, 26);
        $invalid = Totp::invalidCode($user);
        $valid = Totp::code($user);

        // The first attempt is at 10:00:00 (START): the hour runs to 11:00:00.
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->forgetSecondFactorEvents();

        foreach (['10:00:00', '10:12:00', '10:24:00', '10:36:00', '10:48:00'] as $time) {
            $this->travelTo('2026-12-07 '.$time.' UTC');

            for ($i = 0; $i < 4; $i++) {
                $this->postTwoFactorChallenge(['code' => $invalid])
                    ->assertRedirect(self::CHALLENGE)
                    ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
            }
        }

        $this->assertSame(array_fill(0, 20, TwoFactorAuthenticationFailed::class), $this->secondFactorEvents, 'Control: all 20, the 20th included, were checked.');

        // The 21st at 10:50:00, a fresh minute, with the VALID code: refused by the hourly limit
        // until 11:00:00.
        $this->travelTo('2026-12-07 10:50:00 UTC');
        $this->assertRefusedUnchecked($user, $secret, $valid, 'code', '20')->assertHeader('Retry-After', '600');

        // Per account: another account signs in during the same hour, from the same address.
        $this->freshBrowser();
        $this->startTwoFactorLogin($other, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['code' => Totp::code($other)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($other);
        $this->post('/logout');

        // Back to the first pending sign-in.
        $this->freshBrowser();
        $this->withPendingTwoFactorLogin($user);

        // Still refused one second before the hour ends.
        $this->travelTo('2026-12-07 10:59:59 UTC');
        $this->assertRefusedUnchecked($user, $secret, $valid, 'code', '20')->assertHeader('Retry-After', '1');

        // After the hour, the same valid code signs in.
        $this->travelTo('2026-12-07 11:00:01 UTC');
        $this->postTwoFactorChallenge(['code' => $valid])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($this->engine->step(), $this->storedStep($secret));
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Submit a valid second factor and assert it was refused by the limit named by its
     * X-RateLimit-Limit, before the code was checked: 429, still a guest, none of the events of a
     * checked code, and no step recorded by the replay guard.
     */
    private function assertRefusedUnchecked(User $user, string $secret, string $value, string $field, string $limit, ?string $ip = null): TestResponse
    {
        $this->forgetSecondFactorEvents();

        $response = $this->postTwoFactorChallenge([$field => $value], $ip)
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', $limit)
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->assertGuest();
        $this->assertSame([], $this->secondFactorEvents, 'The second factor was not checked.');
        $this->assertNull($this->storedStep($secret), 'The provider accepted no code.');

        return $response;
    }
}
