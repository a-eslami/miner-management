<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\TwoFactorHelpers;

/**
 * Shared setup for the task 6 smoke tests: a frozen Carbon clock, the fixed-clock TOTP engine
 * bound into the app's 2FA provider (design TS3, TS8 5a), and users whose 2FA was set up by
 * Fortify's own action, so the secret comes from the app's provider.
 *
 * The generic helpers are in Tests\Support\TwoFactorHelpers (actingWithRecentPassword() among
 * them) and freshBrowser() is on Tests\TestCase; this trait keeps the values these tests share
 * (password, start time, IP, the engine) and passes them in.
 *
 * Carbon time (rate limiters, password confirmation, the replay store's 300 s TTL) and the TOTP
 * step (the engine) are separate clocks: tests move the engine with advance() and never travel()
 * 300 s or more between accepting a code and checking its replay.
 */
trait InteractsWithTwoFactor
{
    use TwoFactorHelpers;

    protected const PASSWORD = 'quartz-lantern-58-harbor';

    protected const START = '2026-12-07 10:00:00 UTC';

    protected const IP = '203.0.113.21';

    protected FixedClockGoogle2FA $engine;

    protected function setUpTwoFactor(): void
    {
        config(['app.debug' => false]);

        $this->engine = $this->useFixedTwoFactorClock(self::START);
    }

    /**
     * A user loaded back from the database, with every column, as the session guard loads one.
     * actingAs() clears wasRecentlyCreated, and the strict model mode then refuses to read the
     * 2FA columns that the factory never set (MissingAttributeException).
     */
    protected function createUser(string $email = 'dana@example.com'): User
    {
        return User::factory()->create(['email' => $email, 'password' => self::PASSWORD])->fresh();
    }

    /** A user with confirmed 2FA, set up by Fortify's EnableTwoFactorAuthentication action. */
    protected function createUserWithTwoFactor(string $email = 'dana@example.com'): User
    {
        return $this->enableTwoFactorFor($this->createUser($email));
    }

    /** The password step of the sign-in: a 2FA user is sent to the challenge, still a guest. */
    protected function signInWithPassword(User $user): void
    {
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
    }

    /** @param  array<string, string>  $data  code or recovery_code */
    protected function challenge(array $data): TestResponse
    {
        return $this->postTwoFactorChallenge($data, self::IP);
    }

    protected function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
