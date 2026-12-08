<?php

namespace Tests\Feature\AuthSmoke;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * Task 10b: the app offers no "remember me" (design Appendix B, A9), so a `remember` field sent
 * anyway, in the form body, the query string or a JSON body, never yields a remember-me cookie or
 * a stored remember_token: not at the password step, not after the 2FA challenge, and not at the
 * sign-in that follows registration. Control in every case: the sign-in itself still succeeds.
 */
final class RememberMeIgnoredTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const PASSWORD = 'violet-anchor-47-maple';

    /**
     * @return array<string, array{string}>
     */
    public static function transports(): array
    {
        return [
            'form body' => ['form'],
            'query string' => ['query'],
            'JSON body' => ['json'],
        ];
    }

    #[Group('req-1.5')]
    #[Group('req-1.9')]
    #[DataProvider('transports')]
    public function test_1_5_sign_in_without_2fa_ignores_remember(string $transport): void
    {
        $erin = $this->userWithoutRememberToken();
        $credentials = ['email' => 'erin@example.com', 'password' => self::PASSWORD];

        $response = match ($transport) {
            'form' => $this->post('/login', $credentials + ['remember' => '1'])->assertRedirect('/miners'),
            'query' => $this->post('/login?remember=1', $credentials)->assertRedirect('/miners'),
            'json' => $this->postJson('/login', $credentials + ['remember' => true])->assertOk(),
        };

        $this->assertAuthenticatedAs($erin);
        $this->assertNoRememberMe($response, $erin);
    }

    #[Group('req-1.5')]
    #[Group('req-1.9')]
    public function test_sign_in_with_2fa_ignores_remember_through_the_challenge(): void
    {
        $this->useFixedTwoFactorClock();
        $erin = $this->enableTwoFactorFor($this->userWithoutRememberToken());

        // Posted here rather than with startTwoFactorLogin(), which sends no `remember` field.
        $passwordStep = $this->post('/login', [
            'email' => 'erin@example.com',
            'password' => self::PASSWORD,
            'remember' => '1',
        ])->assertRedirect('/two-factor-challenge');

        $this->assertGuest();
        $passwordStep->assertSessionHas('login.id', $erin->getKey());
        $passwordStep->assertSessionHas('login.remember', false);
        $this->assertNoRememberMe($passwordStep, $erin);

        $challenge = $this->postTwoFactorChallenge(['code' => Totp::code($erin)])->assertRedirect('/miners');

        $this->assertAuthenticatedAs($erin);
        $this->assertNoRememberMe($challenge, $erin);
    }

    #[Group('req-1.9')]
    public function test_registration_sign_in_ignores_remember(): void
    {
        $response = $this->post('/register', [
            'name' => 'Erin Example',
            'email' => 'erin@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'remember' => '1',
        ])->assertRedirect('/miners');

        $erin = User::query()->sole();
        $this->assertAuthenticatedAs($erin);
        $this->assertNoRememberMe($response, $erin);
    }

    private function userWithoutRememberToken(): User
    {
        return User::factory()->create([
            'email' => 'erin@example.com',
            'password' => self::PASSWORD,
            'remember_token' => null,
        ]);
    }

    private function assertNoRememberMe(TestResponse $response, User $user): void
    {
        $recaller = $this->app['auth']->guard('web')->getRecallerName();
        $response->assertCookieMissing($recaller);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_', $cookie->getName(), 'No remember-me cookie of any guard.');
        }

        $this->assertNull($user->fresh()?->remember_token, 'No remember_token is stored.');
    }
}
