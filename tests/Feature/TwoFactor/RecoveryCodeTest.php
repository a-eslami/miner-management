<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Recovery codes are single use (2.9): signing in with one invalidates it, and Fortify puts a new
 * code in its place, so the account always holds 8. Design TS3 "2.9" and the traceability row 2.9
 * (task 12b).
 *
 * The codes are read from the database column, decrypted, after every step. Every sign-in goes
 * through the real POST /login and POST /two-factor-challenge.
 */
final class RecoveryCodeTest extends TestCase
{
    use InspectsSecondFactor;
    use RefreshDatabase;
    use TwoFactorScenarios;

    private const RECOVERY_CODE_FORMAT = '/\A[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\z/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
        $this->recordSecondFactorEvents();
    }

    #[Group('req-2.9')]
    public function test_2_9_recovery_code_is_single_use(): void
    {
        $user = $this->createUserWithTwoFactor();
        $before = $this->recoveryCodesAtRest($user);
        $this->assertCount(8, $before);
        $used = $before[3];

        // Sign in with recovery code R.
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->forgetSecondFactorEvents();
        $this->postTwoFactorChallenge(['recovery_code' => $used])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(
            [RecoveryCodeReplaced::class, ValidTwoFactorAuthenticationCodeProvided::class, Login::class],
            $this->secondFactorEvents,
        );

        // R is gone; a new code took its place; the other 7 are unchanged; still 8, all distinct.
        $after = $this->recoveryCodesAtRest($user);
        $this->assertCount(8, $after);
        $this->assertNotContains($used, $after);
        $this->assertCount(8, array_unique($after));
        $this->assertSame(array_diff_key($before, [3 => true]), array_diff_key($after, [3 => true]), 'The other 7 codes are unchanged.');
        $this->assertNotContains($after[3], $before, 'The replacement is a new code.');
        $this->assertMatchesRegularExpression(self::RECOVERY_CODE_FORMAT, $after[3]);

        // Sign out; the password again; R again: refused.
        $this->post('/logout');
        $this->assertGuest();
        $this->freshBrowser();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        $this->forgetSecondFactorEvents();
        $this->postTwoFactorChallenge(['recovery_code' => $used])
            ->assertRedirect(self::CHALLENGE)
            ->assertSessionHasErrors(['recovery_code' => self::INVALID_RECOVERY_CODE_MESSAGE]);
        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'), 'The sign-in is still pending.');
        $this->assertSame([TwoFactorAuthenticationFailed::class], $this->secondFactorEvents, 'Checked and refused.');
        $this->assertSame($after, $this->recoveryCodesAtRest($user), 'The refused code changed nothing.');

        // Control: another of the original codes completes the same pending sign-in.
        $this->postTwoFactorChallenge(['recovery_code' => $before[1]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $final = $this->recoveryCodesAtRest($user);
        $this->assertCount(8, $final);
        $this->assertNotContains($before[1], $final);
        $this->assertNotContains($used, $final);
    }

    /**
     * Each of the 8 original codes works exactly once, in turn; afterwards none of them is left and
     * the account still has 8 codes (the replacements), each of which works.
     */
    #[Group('req-2.9')]
    public function test_2_9_each_original_code_works_once_and_eight_codes_remain(): void
    {
        $user = $this->createUserWithTwoFactor();
        $original = $this->recoveryCodesAtRest($user);

        foreach ($original as $i => $code) {
            $this->signInWithRecoveryCode($user, $code);
            $this->assertAuthenticatedAs($user);

            $now = $this->recoveryCodesAtRest($user);
            $this->assertCount(8, $now, "After code {$i}.");
            $this->assertSame([], array_values(array_intersect(array_slice($original, 0, $i + 1), $now)), "Codes 0..{$i} are gone.");
            $this->assertSame(array_slice($original, $i + 1), array_slice($now, $i + 1), 'The unused codes are unchanged.');

            $this->post('/logout');
            $this->freshBrowser();
        }

        $replacements = $this->recoveryCodesAtRest($user);
        $this->assertCount(8, array_unique($replacements));
        $this->assertSame([], array_values(array_intersect($original, $replacements)));

        // None of the originals works any more.
        $this->travel(61)->seconds();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['recovery_code' => $original[0]])
            ->assertSessionHasErrors(['recovery_code' => self::INVALID_RECOVERY_CODE_MESSAGE]);
        $this->postTwoFactorChallenge(['recovery_code' => $original[7]])
            ->assertSessionHasErrors(['recovery_code' => self::INVALID_RECOVERY_CODE_MESSAGE]);
        $this->assertGuest();

        // Control: a replacement code signs in.
        $this->postTwoFactorChallenge(['recovery_code' => $replacements[0]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Password, then the recovery code, from a guest; then a minute passes, so neither the sign-in
     * limit (5 a minute per email and IP) nor the challenge limit (5 a minute per account) is
     * reached by a loop of sign-ins.
     */
    private function signInWithRecoveryCode(User $user, string $code): void
    {
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['recovery_code' => $code])->assertRedirect('/miners');
        $this->travel(61)->seconds();
    }
}
