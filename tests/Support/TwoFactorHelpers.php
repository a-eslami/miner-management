<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * Two-factor helpers for feature tests that extend Tests\TestCase (design TS3, TS8 5a, 5f).
 *
 * The trait has no constants and no properties, so it composes with test traits and classes that
 * define their own (a password, an IP, the engine property). Every value comes in as an argument.
 *
 * Carbon time (rate limiters, password confirmation, the replay store's TTL) and the TOTP step
 * (the fixed-clock engine) are separate clocks: travel() moves Carbon only; move the engine with
 * FixedClockGoogle2FA::advance() or travelTo().
 */
trait TwoFactorHelpers
{
    /**
     * Freeze Carbon at the instant and bind a fixed-clock TOTP engine standing at the same instant
     * into the app's 2FA provider (FixedClockGoogle2FA::bindInto()).
     *
     * @return FixedClockGoogle2FA the bound engine, for Totp::code() and advance()
     */
    protected function useFixedTwoFactorClock(string $at = FixedClockGoogle2FA::DEFAULT_TIME): FixedClockGoogle2FA
    {
        $this->freezeTime();
        $this->travelTo($at);

        return FixedClockGoogle2FA::at($at)->bindInto($this->app);
    }

    /**
     * Turn 2FA on for the user with Fortify's own EnableTwoFactorAuthentication action, so the
     * secret comes from the app's provider and the TwoFactorAuthenticationEnabled event fires.
     * Confirmed: two_factor_confirmed_at is set to now() directly, without a code and without the
     * TwoFactorAuthenticationConfirmed event. Not confirmed: setup started, as after "Enable".
     *
     * For codes, bind the fixed-clock engine first (useFixedTwoFactorClock()). For a user with 2FA
     * and no events, UserFactory::withTwoFactor() is the alternative.
     *
     * @return User the user loaded back from the database, with every column (strict model mode)
     */
    protected function enableTwoFactorFor(User $user, bool $confirmed = true): User
    {
        $this->app->make(EnableTwoFactorAuthentication::class)($user);

        if ($confirmed) {
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        return $user->fresh();
    }

    /**
     * The password step of the sign-in (POST /login) for a user with confirmed 2FA: Fortify sends
     * the browser to the challenge and keeps the sign-in pending in the session; nobody is signed
     * in yet. Asserts both.
     *
     * @param  string|null  $ip  REMOTE_ADDR for this and the test's later requests; null keeps the current one
     */
    protected function startTwoFactorLogin(User $user, string $password, ?string $ip = null): TestResponse
    {
        if ($ip !== null) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        }

        $response = $this->post('/login', ['email' => $user->email, 'password' => $password])
            ->assertRedirect('/two-factor-challenge');

        $this->assertGuest();

        return $response;
    }

    /**
     * Seed the next request's session with the pending sign-in exactly as Fortify stores it after a
     * correct password (RedirectIfTwoFactorAuthenticatable: login.id and login.remember), without
     * the password step. Combine with freshBrowser() for a browser that holds only that.
     */
    protected function withPendingTwoFactorLogin(User $user, bool $remember = false): static
    {
        return $this->withSession(['login.id' => $user->getKey(), 'login.remember' => $remember]);
    }

    /**
     * POST /two-factor-challenge for the pending sign-in in the session.
     *
     * @param  array<string, string>  $data  code or recovery_code
     * @param  string|null  $ip  REMOTE_ADDR for this and the test's later requests; null keeps the current one
     */
    protected function postTwoFactorChallenge(array $data, ?string $ip = null): TestResponse
    {
        if ($ip !== null) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        }

        return $this->post('/two-factor-challenge', $data);
    }

    /**
     * Sign in as the user with a password confirmed just now, in Carbon time, so routes behind
     * password.confirm open until auth.password_timeout passes (TS8 5f: now()->unix(), never time()).
     */
    protected function actingWithRecentPassword(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }
}
