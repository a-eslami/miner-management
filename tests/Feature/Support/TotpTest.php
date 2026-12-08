<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use LogicException;
use ParagonIE\ConstantTime\Base32;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Self-checks for Totp and for binding the fixed-clock engine into the application's 2FA provider
 * (design.md TS3). The provider is resolved from the container, so these checks apply to Fortify's
 * default provider now and to the replay-guard provider once task 6 binds it (ADR-30).
 */
#[Group('support')]
final class TotpTest extends TestCase
{
    use RefreshDatabase;

    public function test_ts3_code_uses_the_users_decrypted_secret_on_the_fixed_clock(): void
    {
        $engine = (new FixedClockGoogle2FA)->bindInto($this->app);
        $secret = self::secret(1);
        $user = self::userWithSecret($secret);

        $this->assertSame($secret, Totp::secret($user));
        $this->assertNotSame($secret, $user->getAttributes()['two_factor_secret'], 'Stored encrypted.');
        $this->assertSame($engine->oathTotp($secret, $engine->step()), Totp::code($user));
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', Totp::code($user));

        $engine->advance();
        $this->assertSame($engine->oathTotp($secret, $engine->step()), Totp::code($user), 'Follows the engine clock.');
        $this->assertSame($engine->oathTotp($secret, 42), Totp::codeAtStep($secret, 42));
    }

    public function test_ts3_invalid_code_never_verifies_within_four_steps(): void
    {
        $engine = (new FixedClockGoogle2FA)->bindInto($this->app);

        for ($i = 0; $i < 25; $i++) {
            $secret = self::secret($i);
            $invalid = Totp::invalidCodeForSecret($secret);

            $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $invalid);

            for ($step = $engine->step() - 4; $step <= $engine->step() + 4; $step++) {
                $this->assertNotSame($engine->oathTotp($secret, $step), $invalid, "secret {$i}, step offset ".($step - $engine->step()));
            }
        }

        $user = self::userWithSecret(self::secret(99));
        $this->assertFalse($engine->verifyKey(self::secret(99), Totp::invalidCode($user), Totp::INVALID_CODE_WINDOW));
    }

    /**
     * The provider in the container must check codes against the fixed clock after bindInto(),
     * even when it was resolved before the binding. The wrong-step checks run first: a provider
     * with a replay cache could otherwise refuse them for the wrong reason.
     */
    public function test_ts3_bound_engine_drives_the_applications_2fa_provider(): void
    {
        $before = $this->app->make(TwoFactorAuthenticationProvider::class);
        $engine = (new FixedClockGoogle2FA)->bindInto($this->app);
        $provider = $this->app->make(TwoFactorAuthenticationProvider::class);
        $secret = self::secret(7);
        $realStep = (new Google2FA)->getTimestamp();

        $this->assertNotSame($before, $provider, 'The resolved provider is rebuilt with the fixed engine.');
        $this->assertSame($engine, $this->app->make(Google2FA::class));
        $this->assertGreaterThan(4, abs($realStep - $engine->step()), 'Precondition: the wall clock is far from the fixed clock.');

        $this->assertFalse($provider->verify($secret, $engine->oathTotp($secret, $realStep)), 'A wall-clock code is refused.');
        $this->assertFalse($provider->verify($secret, $engine->oathTotp($secret, $engine->step() + 3)), 'A code three steps ahead is refused.');
        $this->assertTrue($provider->verify($secret, Totp::codeForSecret($secret)), 'The fixed-clock code is accepted.');
    }

    public function test_ts3_totp_refuses_to_use_a_wall_clock_engine(): void
    {
        $user = self::userWithSecret(self::secret(3));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('fixed-clock engine');

        Totp::code($user);
    }

    public function test_ts3_bind_into_refuses_a_provider_registered_as_a_bare_instance(): void
    {
        $container = new Container;
        $container->instance(TwoFactorAuthenticationProvider::class, $this->app->make(TwoFactorAuthenticationProvider::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must be registered with bind() or singleton()');

        (new FixedClockGoogle2FA)->bindInto($container);
    }

    public function test_ts3_secret_of_a_user_without_2fa_is_an_error(): void
    {
        $this->expectException(LogicException::class);

        Totp::secret(User::factory()->create());
    }

    // ---------------------------------------------------------------------------------------------

    /** A deterministic 32-character base32 secret. */
    private static function secret(int $seed): string
    {
        return substr(Base32::encodeUpperUnpadded(hash('sha256', 'minertest-totp-'.$seed, true)), 0, 32);
    }

    private static function userWithSecret(string $secret): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }
}
