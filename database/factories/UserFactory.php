<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * A user with confirmed two-factor authentication (design TD10), stored exactly as Fortify's
     * EnableTwoFactorAuthentication and ConfirmTwoFactorAuthentication store it: a secret from the
     * application's 2FA provider and 8 recovery codes, both encrypted with Fortify's encrypter,
     * and the confirmation time.
     *
     * Every column of the users table then has a value, so the strict model mode never finds a
     * missing attribute, and the created model can go straight to actingAs() without fresh().
     * In tests, bind the fixed-clock engine (FixedClockGoogle2FA::bindInto) first if codes are
     * needed; Totp::secret() and Totp::code() read the secret back.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes): array => [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(
                app(TwoFactorAuthenticationProvider::class)->generateSecretKey(
                    (int) config('fortify-options.two-factor-authentication.secret-length', 16),
                ),
            ),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(
                Collection::times(8, static fn (): string => RecoveryCode::generate())->all(),
                JSON_THROW_ON_ERROR,
            )),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
