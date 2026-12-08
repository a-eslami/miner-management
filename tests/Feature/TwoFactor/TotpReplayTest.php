<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * TOTP replay (2.8, 10.3; ADR-30, threat TH15): an accepted code records the time step it MATCHED
 * for the account, and any later code that matches the same or an earlier step is refused, at the
 * sign-in challenge and after the setup confirmation alike. Design TS3 "2.8 replay" and the
 * traceability rows 2.8 and 10.3 (task 12b).
 *
 * Every sign-in goes through the real POST /login and POST /two-factor-challenge. Each user has a
 * fixed secret, so the codes of every step are known and distinct. The fixed-clock engine moves
 * the TOTP step; Carbon stays frozen, so the replay record (300 s TTL, Carbon time) never expires
 * during a test. The challenge allows 5 attempts a minute per account (2.10): no test makes more,
 * so every refusal here is the replay guard's, never the limiter's 429.
 *
 * Each refusal is shown to be a checked-and-refused code (TwoFactorAuthenticationFailed fired, the
 * user is still a guest, the sign-in still pending), and each test ends with a positive control.
 */
final class TotpReplayTest extends TestCase
{
    use InspectsSecondFactor;
    use RefreshDatabase;
    use TwoFactorScenarios;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
        $this->recordSecondFactorEvents();
    }

    #[Group('req-2.8')]
    public function test_2_8_reused_totp_code_refused(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 1);
        $step = $this->engine->step();
        $code = Totp::code($user);

        // 1. Sign in with code C.
        $this->signInWith($user, $code);
        $this->assertSame($step, $this->storedStep($secret), 'The step C matched is recorded.');

        // 2. Sign out.
        $this->post('/logout');
        $this->assertGuest();
        $this->freshBrowser();

        // 3. The password again, then C again, in the same time step: refused.
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->assertSame($code, Totp::code($user), 'Precondition: C is still the current code.');

        $this->assertReplayRefused($user, $code);
        $this->assertSame($step, $this->storedStep($secret), 'The record is unchanged.');

        // Control: the next step's fresh code completes the same pending sign-in.
        $this->engine->advance();
        $fresh = Totp::code($user);
        $this->assertNotSame($code, $fresh);

        $this->postTwoFactorChallenge(['code' => $fresh])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($step + 1, $this->storedStep($secret));
    }

    /** 10.3 (a), TH15: a current-step code, replayed in its own step and in the next one. */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_current_step_code_replay_refused(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 2);
        $step = $this->engine->step();
        $code = Totp::codeAtStep($secret, $step);

        $this->signInWith($user, $code);
        $this->assertSame($step, $this->storedStep($secret));

        $this->post('/logout');
        $this->freshBrowser();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        // In the same step.
        $this->assertReplayRefused($user, $code);

        // In the next step, while C is still inside the ±1 window: a plain TOTP check would pass it.
        $this->engine->advance();
        $this->assertTrue($this->engine->verifyKey($secret, $code, 1), 'Precondition: C is still a valid TOTP code.');
        $this->assertReplayRefused($user, $code);
        $this->assertSame($step, $this->storedStep($secret), 'Refusals record nothing.');

        // Control: the current code of the new step is accepted and recorded.
        $this->postTwoFactorChallenge(['code' => Totp::codeAtStep($secret, $step + 1)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($step + 1, $this->storedStep($secret));
    }

    /**
     * 10.3 (b), TH15: a code that matched the NEXT step is recorded under that step, so it is
     * refused again in the step it was used in, and once the clock reaches its own step (and
     * after). The never-used code of the earlier, current step is refused too.
     */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_next_step_code_replay_refused_in_same_and_next_step(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 3);
        $step = $this->engine->step();
        $next = Totp::codeAtStep($secret, $step + 1);
        $current = Totp::codeAtStep($secret, $step);
        $this->assertNotSame($current, $next);

        // At step N, the code of step N + 1 is accepted, and N + 1 (the matched step) is recorded.
        $this->signInWith($user, $next);
        $this->assertSame($step + 1, $this->storedStep($secret), 'The MATCHED step, not the current one.');

        $this->post('/logout');
        $this->freshBrowser();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        // Same step N: the replay is refused.
        $this->assertReplayRefused($user, $next);

        // An earlier step: the code of step N was never used, is valid TOTP now, and is refused.
        $this->assertTrue($this->engine->verifyKey($secret, $current, 1), 'Precondition: a valid TOTP code.');
        $this->assertReplayRefused($user, $current);

        // The clock reaches N + 1, where the replayed code is the current code: still refused.
        $this->engine->advance();
        $this->assertSame($next, Totp::code($user), 'Precondition: it is now the current code.');
        $this->assertReplayRefused($user, $next);
        $this->assertSame($step + 1, $this->storedStep($secret), 'Refusals record nothing.');

        // Control (5th attempt this minute): at N + 2 the current code is accepted.
        $this->engine->advance();
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($step + 2, $this->storedStep($secret));
    }

    /** 10.3 (c): a code for a later step than the recorded one is accepted, inside the window. */
    #[Group('req-10.3')]
    public function test_10_3_later_step_accepted(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 4);
        $step = $this->engine->step();

        $this->signInWith($user, Totp::codeAtStep($secret, $step));
        $this->assertSame($step, $this->storedStep($secret));

        // Still at step N, the code of N + 1 is later than the record: accepted.
        $this->signOutAndSignInWith($user, Totp::codeAtStep($secret, $step + 1));
        $this->assertSame($step + 1, $this->storedStep($secret));

        // At N + 1, the code of N + 2.
        $this->engine->advance();
        $this->signOutAndSignInWith($user, Totp::codeAtStep($secret, $step + 2));
        $this->assertSame($step + 2, $this->storedStep($secret));

        // Much later, the current code.
        $this->engine->advance(5);
        $this->signOutAndSignInWith($user, Totp::code($user));
        $this->assertSame($step + 6, $this->storedStep($secret));
    }

    /** 10.3 (d): the code that confirmed the 2FA setup is recorded and cannot then sign in. */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_code_used_to_confirm_setup_cannot_sign_in(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);
        $this->from(self::SETTINGS)->post(route('two-factor.enable'))->assertSessionHasNoErrors();
        $secret = $this->useFixedSecret($user->refresh(), 5);
        $step = $this->engine->step();
        $code = Totp::code($user);

        // Confirm the setup through the real route with code C.
        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => $code])
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame($step, $this->storedStep($secret), 'Setup confirmation records the step too.');

        $this->post('/logout');
        $this->assertGuest();
        $this->freshBrowser();

        // The first sign-in, in the same step, with the same code C: refused.
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->assertReplayRefused($user, $code);

        // Control: one step later a fresh code signs in.
        $this->engine->advance();
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($step + 1, $this->storedStep($secret));
    }

    /**
     * 10.3 (e), task 6a: while another verification for the account holds the lock, a valid,
     * never-used code is refused at once, and nothing is recorded; once the lock is free the same
     * code is accepted.
     */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_concurrent_verification_refused_while_lock_is_held(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = $this->useFixedSecret($user, 6);
        $code = Totp::code($user);
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        $held = $this->replayLock($secret);
        $this->assertTrue($held->get(), 'Precondition: the lock was free; the test now holds it.');

        $this->assertReplayRefused($user, $code);
        $this->assertNull($this->storedStep($secret), 'Nothing was recorded.');

        $this->assertTrue($held->release());

        // Control: the same code, unused so far, signs in once the lock is free.
        $this->forgetSecondFactorEvents();
        $this->postTwoFactorChallenge(['code' => $code])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame([ValidTwoFactorAuthenticationCodeProvided::class, Login::class], $this->secondFactorEvents);
        $this->assertSame($this->engine->step(), $this->storedStep($secret));
    }

    /**
     * 10.3 (f): the record and the lock are per account. B's code matches the same step that A's
     * record holds, so a shared record would refuse it; and A signs in while B's lock is held.
     */
    #[Group('req-10.3')]
    public function test_10_3_accounts_do_not_share_a_replay_record_or_lock(): void
    {
        $alice = $this->createUserWithTwoFactor('alice@example.com');
        $bob = $this->createUserWithTwoFactor('bob@example.com');
        $aliceSecret = $this->useFixedSecret($alice, 7);
        $bobSecret = $this->useFixedSecret($bob, 8);
        $step = $this->engine->step();

        $this->signInWith($alice, Totp::codeAtStep($aliceSecret, $step));
        $this->assertSame($step, $this->storedStep($aliceSecret));
        $this->assertNull($this->storedStep($bobSecret), 'Nothing recorded for Bob yet.');

        // Bob, in another browser, in the same step N that Alice's record holds: accepted.
        $this->post('/logout');
        $this->freshBrowser();
        $this->signInWith($bob, Totp::codeAtStep($bobSecret, $step));
        $this->assertSame($step, $this->storedStep($bobSecret));
        $this->assertSame($step, $this->storedStep($aliceSecret), "Alice's record is untouched.");

        // While another verification holds Bob's lock, Alice still signs in.
        $this->post('/logout');
        $this->freshBrowser();
        $bobsLock = $this->replayLock($bobSecret);
        $this->assertTrue($bobsLock->get());

        $this->signInWith($alice, Totp::codeAtStep($aliceSecret, $step + 1));
        $this->assertSame($step + 1, $this->storedStep($aliceSecret));
        $this->assertSame($step, $this->storedStep($bobSecret));

        $this->assertTrue($bobsLock->release());
    }

    // ---------------------------------------------------------------------------------------------

    /** The full sign-in from a guest: password, then the code; asserts that it signs the user in. */
    private function signInWith(User $user, string $code): void
    {
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        $this->forgetSecondFactorEvents();
        $this->postTwoFactorChallenge(['code' => $code])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame([ValidTwoFactorAuthenticationCodeProvided::class, Login::class], $this->secondFactorEvents);
    }

    private function signOutAndSignInWith(User $user, string $code): void
    {
        $this->post('/logout');
        $this->assertGuest();
        $this->freshBrowser();

        $this->signInWith($user, $code);
    }

    /**
     * The code was checked and refused at the challenge (not a 429): the invalid-code error, still
     * a guest, the sign-in still pending, and exactly one TwoFactorAuthenticationFailed event.
     */
    private function assertReplayRefused(User $user, string $code): void
    {
        $this->forgetSecondFactorEvents();

        $this->postTwoFactorChallenge(['code' => $code])
            ->assertRedirect(self::CHALLENGE)
            ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);

        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'), 'The sign-in is still pending.');
        $this->assertSame([TwoFactorAuthenticationFailed::class], $this->secondFactorEvents, 'Checked and refused.');
    }
}
