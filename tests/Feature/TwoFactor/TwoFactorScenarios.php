<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\TwoFactorHelpers;

/**
 * Shared setup for the 2FA criterion tests (task 12a; design TS3, TS8 5a, 5c, 5f).
 *
 * Every test starts with Carbon frozen at START and the fixed-clock TOTP engine bound into the
 * app's 2FA provider, so codes never depend on the wall clock. The generic helpers come from
 * Tests\Support\TwoFactorHelpers; this trait only holds the values the tests share and a few
 * readers of raw state.
 */
trait TwoFactorScenarios
{
    use TwoFactorHelpers;

    protected const PASSWORD = 'basalt-meridian-41-orchard';

    protected const START = '2026-12-07 10:00:00 UTC';

    protected const IP = '203.0.113.47';

    protected const SETTINGS = '/settings/two-factor';

    protected const CHALLENGE = '/two-factor-challenge';

    protected const INVALID_CODE_MESSAGE = 'The provided two factor authentication code was invalid.';

    protected const INVALID_RECOVERY_CODE_MESSAGE = 'The provided two factor recovery code was invalid.';

    protected FixedClockGoogle2FA $engine;

    protected function setUpTwoFactorScenario(): void
    {
        config(['app.debug' => false]);

        $this->engine = $this->useFixedTwoFactorClock(self::START);
    }

    /**
     * A user loaded back from the database with every column, as the session guard loads one, so
     * the strict model mode can read the 2FA columns the factory never set.
     */
    protected function createUser(string $email = 'nadia@example.com'): User
    {
        return User::factory()->create(['email' => $email, 'password' => self::PASSWORD])->fresh();
    }

    /** A user with confirmed 2FA, set up by Fortify's own EnableTwoFactorAuthentication action. */
    protected function createUserWithTwoFactor(string $email = 'nadia@example.com'): User
    {
        return $this->enableTwoFactorFor($this->createUser($email));
    }

    /** The password step of a sign-in, from the test's client IP, with no assertion. */
    protected function submitPassword(User $user, string $password = self::PASSWORD): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => $user->email, 'password' => $password]);
    }

    /**
     * The three 2FA columns exactly as the database holds them (ciphertext, not model casts).
     *
     * @return array{two_factor_secret: ?string, two_factor_recovery_codes: ?string, two_factor_confirmed_at: ?string}
     */
    protected function rawTwoFactorColumns(User $user): array
    {
        $row = DB::table('users')
            ->where('id', $user->id)
            ->first(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);

        $this->assertNotNull($row, "User {$user->id} exists.");

        return (array) $row;
    }

    protected function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
