<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task 6a: UserFactory::withTwoFactor() (design TD10) gives a user whose 2FA is stored exactly as
 * Fortify stores it, and who can be used straight away under the strict model mode.
 */
final class UserFactoryTwoFactorStateTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    #[Group('req-2.12')]
    public function test_2_12_the_state_stores_an_encrypted_secret_8_encrypted_recovery_codes_and_the_confirmation_time(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $raw = $user->fresh()?->getAttributes() ?? [];

        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());
        $this->assertTrue(now()->equalTo($user->two_factor_confirmed_at));

        // Encrypted at rest with Fortify's encrypter, as EnableTwoFactorAuthentication does.
        $secret = Fortify::currentEncrypter()->decrypt($raw['two_factor_secret']);
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/', $secret, 'A 32-character base32 secret from the provider (config/fortify.php secret-length).');
        $this->assertStringNotContainsString($secret, (string) $raw['two_factor_secret']);
        $this->assertSame($secret, Totp::secret($user));

        $codes = json_decode(Fortify::currentEncrypter()->decrypt($raw['two_factor_recovery_codes']), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));
        $this->assertSame($codes, $user->recoveryCodes());

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\z/', $code);
            $this->assertStringNotContainsString($code, (string) $raw['two_factor_recovery_codes']);
        }

        // Each user gets its own secret.
        $this->assertNotSame($secret, Totp::secret(User::factory()->withTwoFactor()->create()));
    }

    #[Group('req-2.5')]
    public function test_2_5_a_factory_user_signs_in_through_the_challenge_with_a_fixed_clock_code(): void
    {
        $user = User::factory()->withTwoFactor()->create(['email' => 'gina@example.com', 'password' => self::PASSWORD]);

        $this->signInWithPassword($user);
        $this->challenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /** No fresh(): every column has a value, so the strict mode finds no missing attribute. */
    #[Group('req-2.4')]
    public function test_2_4_the_created_model_works_with_acting_as_under_the_strict_model_mode(): void
    {
        $this->assertTrue(User::preventsAccessingMissingAttributes(), 'Precondition: strict mode is on.');

        $user = User::factory()->withTwoFactor()->create();

        $page = $this->actingWithRecentPassword($user)->get('/settings/two-factor')->assertOk();

        $this->assertNotNull($this->document($page)->querySelector('[data-two-factor-state="on"]'));
        $page->assertSeeText($user->recoveryCodes()[0]);
    }
}
