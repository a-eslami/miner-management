<?php

namespace Tests\Feature\TwoFactorSmoke;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task F1 (2.13, 10.8, ADR-37, gate 3 S-M2 and S-L2): once 2FA is on, no page or endpoint gives
 * the TOTP secret or its QR code again, and a new secret is 32 base32 characters.
 *
 * Fortify's JSON routes the UI never used are not registered (FortifyServiceProvider calls
 * Fortify::ignoreRoutes(); routes/web.php declares the rest). The settings page shows the secret
 * only while setup is pending.
 */
final class TwoFactorSecretExposureTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    /** Fortify's JSON routes that F1 removed: name => GET URI. */
    private const REMOVED = [
        'two-factor.qr-code' => '/user/two-factor-qr-code',
        'two-factor.secret-key' => '/user/two-factor-secret-key',
        'two-factor.recovery-codes' => '/user/two-factor-recovery-codes',
        'password.confirmation' => '/user/confirmed-password-status',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    #[Group('req-10.8')]
    #[Group('req-2.13')]
    public function test_2_13_the_unused_fortify_json_routes_are_not_registered(): void
    {
        foreach (array_keys(self::REMOVED) as $name) {
            $this->assertFalse(Route::has($name), "{$name} is not registered.");
        }

        // The routes the settings page posts to are still there, behind auth and password.confirm.
        foreach (['two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.regenerate-recovery-codes'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "{$name} is registered.");
            $this->assertSame(['web', 'auth:web', 'password.confirm'], $route->gatherMiddleware(), $name);
        }
    }

    /**
     * With 2FA on and a fresh password confirmation, which used to be all these routes asked for,
     * each URL answers 404, or 405 for the recovery codes URL (its POST, regenerate, still exists),
     * as an HTML page and as JSON, and nothing in any answer is the secret, the otpauth URL or a
     * recovery code.
     */
    #[Group('req-2.13')]
    public function test_2_13_with_2fa_on_the_removed_urls_give_nothing_back(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = Totp::secret($user);
        $codes = $user->recoveryCodes();
        $this->assertCount(8, $codes);

        foreach (self::REMOVED as $name => $uri) {
            $expected = $name === 'two-factor.recovery-codes' ? 405 : 404;

            $html = $this->actingWithRecentPassword($user)->get($uri)->assertStatus($expected);
            $json = $this->actingWithRecentPassword($user)->getJson($uri)->assertStatus($expected);

            if ($expected === 404) {
                $html->assertSeeText('Page not found');
                $json->assertExactJson(['message' => 'Not found.']);
            }

            foreach ([$html, $json] as $response) {
                $this->assertDiscloses(false, $response, $secret, $codes, "GET {$uri}");
            }
        }
    }

    /** The settings page shows the secret and QR code while setup is pending, and never after. */
    #[Group('req-2.1')]
    #[Group('req-2.13')]
    public function test_2_13_the_settings_page_shows_the_secret_only_while_pending(): void
    {
        $user = $this->createUser();

        $this->actingWithRecentPassword($user)
            ->from('/settings/two-factor')
            ->post('/user/two-factor-authentication')
            ->assertRedirect('/settings/two-factor');

        $user->refresh();
        $secret = Totp::secret($user);

        $pending = $this->actingWithRecentPassword($user)->get('/settings/two-factor')->assertOk();
        $this->assertDiscloses(true, $pending, $secret, [], 'pending settings page');
        $this->assertStringContainsString('data-two-factor-qr-code', (string) $pending->getContent());

        $this->actingWithRecentPassword($user)
            ->from('/settings/two-factor')
            ->post('/user/confirmed-two-factor-authentication', ['code' => Totp::code($user, $this->engine)])
            ->assertRedirect('/settings/two-factor')
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertNotNull($user->two_factor_confirmed_at);

        $on = $this->actingWithRecentPassword($user)->get('/settings/two-factor')->assertOk();
        $this->assertDiscloses(false, $on, $secret, [], 'settings page with 2FA on');
        $this->assertStringNotContainsString('data-two-factor-qr-code', (string) $on->getContent());
        $this->assertStringNotContainsString('data-two-factor-secret', (string) $on->getContent());
    }

    /** S-L2: Fortify asks the provider for a 32-character base32 secret (160 bits). */
    #[Group('req-2.1')]
    public function test_a_newly_enabled_secret_is_32_base32_characters(): void
    {
        $this->assertSame(32, config('fortify-options.two-factor-authentication.secret-length'));

        $user = $this->createUser();

        $this->actingWithRecentPassword($user)
            ->from('/settings/two-factor')
            ->post('/user/two-factor-authentication')
            ->assertRedirect('/settings/two-factor');

        $secret = Totp::secret($user->refresh());
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/', $secret);

        // The page shows it in 8 groups of 4, and a code from it confirms setup.
        $text = trim((string) $this->document($this->actingWithRecentPassword($user)->get('/settings/two-factor'))
            ->querySelector('[data-two-factor-secret]')?->textContent);
        $this->assertSame(implode(' ', str_split($secret, 4)), $text);

        $this->actingWithRecentPassword($user)
            ->from('/settings/two-factor')
            ->post('/user/confirmed-two-factor-authentication', ['code' => Totp::codeForSecret($secret, $this->engine)])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($user->refresh()->two_factor_confirmed_at);
    }

    /**
     * Whether the response body shows the secret (raw or grouped by 4), its otpauth URL or a
     * recovery code.
     *
     * @param  list<string>  $codes
     */
    private function assertDiscloses(bool $expected, TestResponse $response, string $secret, array $codes, string $label): void
    {
        $body = (string) $response->getContent();
        $shown = str_contains($body, $secret)
            || str_contains($body, implode(' ', str_split($secret, 4)))
            || str_contains($body, 'otpauth');

        $this->assertSame($expected, $shown, "{$label}: the secret is ".($expected ? 'shown' : 'not shown').'.');

        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $body, "{$label}: no recovery code.");
        }
    }
}
