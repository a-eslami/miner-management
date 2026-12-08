<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task 6: the 2FA settings page (GET /settings/two-factor) and Fortify's 2FA routes it posts to:
 * setup with QR code and secret text, confirmation, recovery codes, password confirmation and
 * encryption at rest (2.1-2.4, 2.11, 2.12).
 */
final class TwoFactorSettingsTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private const SETTINGS = '/settings/two-factor';

    private const INVALID_CODE_MESSAGE = 'The provided two factor authentication code was invalid.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    #[Group('req-2.1')]
    #[Group('req-nfr10')]
    public function test_2_1_setup_shows_a_qr_code_and_the_same_secret_as_text(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);

        // Off: an explanation and the Enable form, nothing else.
        $off = $this->document($this->getSettings()->assertSeeText('Two-factor authentication is off'));
        $this->assertNotNull($off->querySelector('[data-two-factor-state="off"]'));
        $this->assertFormPosts($off, route('two-factor.enable'), 'POST');
        $this->assertNull($off->querySelector('img'));

        $this->from(self::SETTINGS)->post('/user/two-factor-authentication')
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHas('status', 'two-factor-authentication-enabled');

        $user->refresh();
        $secret = Totp::secret($user);
        $this->assertSame(32, strlen($secret), 'Fortify asks the provider for a 32-character secret (config/fortify.php secret-length).');
        $this->assertNull($user->two_factor_confirmed_at, 'Not on until a code confirms it.');

        // Pending: the QR code, the same secret as text, and the confirmation form.
        $response = $this->getSettings()->assertSeeText('Add the account to your authenticator app, then enter a code', false);
        $pending = $this->document($response);
        $this->assertNotNull($pending->querySelector('[data-two-factor-state="pending"]'));

        $image = $pending->querySelector('img[data-two-factor-qr-code]');
        $this->assertInstanceOf(Element::class, $image);
        $src = (string) $image->getAttribute('src');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $src);
        $svg = base64_decode(substr($src, strlen('data:image/svg+xml;base64,')), true);
        $this->assertSame($user->twoFactorQrCodeSvg(), $svg, 'The QR code is the account\'s otpauth URL.');
        $this->assertStringContainsString('secret='.$secret, $user->twoFactorQrCodeUrl(), 'The QR code encodes the secret shown as text.');
        $this->assertStringContainsString('<svg', (string) $svg);
        $this->assertNotSame('', trim((string) $image->getAttribute('alt')), 'The QR code has alt text.');

        $text = trim((string) $pending->querySelector('[data-two-factor-secret]')?->textContent);
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{4}( [A-Z2-7]{4})*( [A-Z2-7]{1,3})?\z/', $text, 'Grouped by 4.');
        $this->assertSame($secret, str_replace(' ', '', $text), 'The text is the same secret.');

        $this->assertFormPosts($pending, route('two-factor.confirm'), 'POST');
        $code = $pending->querySelector('input#code');
        $this->assertSame('code', $code?->getAttribute('name'));
        $this->assertSame('one-time-code', $code?->getAttribute('autocomplete'));
        $this->assertSame('numeric', $code?->getAttribute('inputmode'));
        $this->assertNotSame('', trim((string) $pending->querySelector('label[for="code"]')?->textContent));

        $this->assertNoInlineCodeAndOnlySameOriginOrDataImages($pending);
        $this->assertProtectedPageHeaders($response);

        // Fortify creates the recovery codes with the secret; they are shown only once 2FA is on.
        foreach ($user->recoveryCodes() as $recoveryCode) {
            $response->assertDontSeeText($recoveryCode);
        }
    }

    #[Group('req-2.2')]
    #[Group('req-2.4')]
    public function test_2_2_2_4_a_valid_code_turns_2fa_on_and_the_recovery_codes_are_shown(): void
    {
        $user = $this->pendingUser();

        $this->from(self::SETTINGS)->post('/user/confirmed-two-factor-authentication', ['code' => Totp::code($user)])
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'two-factor-authentication-confirmed');

        $user->refresh();
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());

        $response = $this->getSettings()->assertSeeText('Two-factor authentication is now on. Save your recovery codes somewhere safe.');
        $on = $this->document($response);
        $this->assertNotNull($on->querySelector('[data-two-factor-state="on"]'));
        $this->assertNull($on->querySelector('img'), 'No QR code once 2FA is on.');
        $this->assertNull($on->querySelector('[data-two-factor-secret]'), 'No secret once 2FA is on.');

        // 2.4: the 8 single-use codes, in a <details> element that is open right after enabling.
        $codes = $user->recoveryCodes();
        $this->assertCount(8, $codes);
        $details = $on->querySelector('details[data-recovery-codes]');
        $this->assertInstanceOf(Element::class, $details);
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertSame($codes, array_map(
            static fn (Element $item): string => trim((string) $item->textContent),
            iterator_to_array($details->querySelectorAll('li')),
        ));

        $this->assertFormPosts($on, route('two-factor.regenerate-recovery-codes'), 'POST');
        $this->assertFormPosts($on, route('two-factor.disable'), 'DELETE');
        $this->assertNoInlineCodeAndOnlySameOriginOrDataImages($on);
        $this->assertProtectedPageHeaders($response);

        // On a later visit the codes are still there, behind a closed <details>.
        $later = $this->document($this->getSettings());
        $this->assertFalse($later->querySelector('details[data-recovery-codes]')?->hasAttribute('open'));
        $this->assertCount(8, $later->querySelectorAll('details[data-recovery-codes] li'));

        // Regenerating replaces all of them and shows the new ones.
        $this->from(self::SETTINGS)->post('/user/two-factor-recovery-codes')
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHas('status', 'recovery-codes-generated');
        $newCodes = $user->refresh()->recoveryCodes();
        $this->assertSame([], array_intersect($codes, $newCodes));
        $regenerated = $this->getSettings()->assertSeeText('New recovery codes were generated. The old codes no longer work.');
        $this->assertTrue($this->document($regenerated)->querySelector('details[data-recovery-codes]')?->hasAttribute('open'));
        $regenerated->assertSeeText($newCodes[0]);
        $regenerated->assertDontSeeText($codes[0]);
    }

    #[Group('req-2.3')]
    public function test_2_3_an_invalid_or_malformed_code_keeps_2fa_off_and_shows_the_error(): void
    {
        $user = $this->pendingUser();
        $valid = Totp::code($user);

        // TrimStrings removes surrounding whitespace before Fortify sees the code; inner spaces stay.
        foreach ([Totp::invalidCode($user), '', '12345', '1234567', 'abcdef', substr($valid, 0, 3).' '.substr($valid, 3), $valid.'0'] as $code) {
            $this->from(self::SETTINGS)->post('/user/confirmed-two-factor-authentication', ['code' => $code])
                ->assertRedirect(self::SETTINGS)
                ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code' => self::INVALID_CODE_MESSAGE]);

            $this->assertNull($user->refresh()->two_factor_confirmed_at, 'Still off after '.json_encode($code));
        }

        // The page shows the pending state with the error on the code field (design TD11).
        $response = $this->from(self::SETTINGS)->followingRedirects()
            ->post('/user/confirmed-two-factor-authentication', ['code' => Totp::invalidCode($user)])
            ->assertOk();
        $document = $this->document($response);

        $this->assertNotNull($document->querySelector('[data-two-factor-state="pending"]'));
        $this->assertStringStartsWith('Error: ', $document->title);
        $this->assertStringContainsString(self::INVALID_CODE_MESSAGE, (string) $document->querySelector('#code-error')?->textContent);
        $input = $document->querySelector('input#code');
        $this->assertSame('true', $input?->getAttribute('aria-invalid'));
        $this->assertSame('code-error', $input?->getAttribute('aria-describedby'));
        $this->assertSame('', (string) $input?->getAttribute('value'), 'The code is never refilled.');
        $summary = $document->querySelector('#error-summary');
        $this->assertSame('alert', $summary?->getAttribute('role'));
        $this->assertNotNull($summary?->querySelector('a[href="#code"]'));

        $this->assertFalse($user->refresh()->hasEnabledTwoFactorAuthentication());

        // The valid code still works: the refused attempts recorded nothing.
        $this->from(self::SETTINGS)->post('/user/confirmed-two-factor-authentication', ['code' => $valid])
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());
    }

    #[Group('req-2.11')]
    public function test_2_11_enable_disable_and_regenerate_need_a_password_confirmed_in_the_last_15_minutes(): void
    {
        $user = $this->createUserWithTwoFactor();
        $off = $this->createUser('erin@example.com');
        $codes = $user->recoveryCodes();
        $secret = $user->two_factor_secret;

        // Confirmed 15 minutes and 1 second ago: too old (auth.password_timeout = 900).
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->travel(901)->seconds();

        $this->get(self::SETTINGS)->assertRedirect('/user/confirm-password');
        $this->from(self::SETTINGS)->delete('/user/two-factor-authentication')->assertRedirect('/user/confirm-password');
        $this->from(self::SETTINGS)->post('/user/two-factor-recovery-codes')->assertRedirect('/user/confirm-password');

        $user->refresh();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication(), 'Disable was refused.');
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertSame($codes, $user->recoveryCodes(), 'Regenerate was refused.');

        // Confirming the password leads back to the settings page, where disabling now works.
        // (Same browser on purpose: RequirePassword saved the intended URL in this browser's
        // session. The test uses the array session driver, so Tests\TestCase::freshBrowser() would
        // discard that session, with the intended URL and the signed-in user, and nothing could be
        // carried over in a cookie.)
        $this->post('/user/confirm-password', ['password' => self::PASSWORD])->assertRedirect(self::SETTINGS);

        $this->from(self::SETTINGS)->delete('/user/two-factor-authentication')
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHas('status', 'two-factor-authentication-disabled');

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->getSettings()->assertSeeText('Two-factor authentication is now off.');

        // Enabling, for another user whose password was never confirmed, is refused too.
        $this->freshBrowser();
        $this->actingAs($off)->from(self::SETTINGS)->post('/user/two-factor-authentication')->assertRedirect('/user/confirm-password');
        $this->assertNull($off->refresh()->two_factor_secret, 'Enable was refused.');
    }

    #[Group('req-2.11')]
    #[Group('req-1.10')]
    public function test_2_11_the_settings_page_needs_sign_in_and_a_recent_password_and_is_linked_from_the_layout(): void
    {
        $this->get(self::SETTINGS)->assertRedirect('/login');

        $user = $this->createUser();
        $this->actingAs($user)->get(self::SETTINGS)->assertRedirect('/user/confirm-password');

        // The navigation links to it, and marks it as the current page there.
        $miners = $this->document($this->get('/miners')->assertOk());
        $link = $miners->querySelector('nav a[href="'.route('settings.two-factor').'"]');
        $this->assertSame('Two-factor authentication', trim((string) $link?->textContent));
        $this->assertFalse($link?->hasAttribute('aria-current'));

        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $settings = $this->document($this->getSettings());
        $this->assertSame('page', $settings->querySelector('nav a[href="'.route('settings.two-factor').'"]')?->getAttribute('aria-current'));
    }

    #[Group('req-2.12')]
    public function test_2_12_the_database_holds_the_secret_and_recovery_codes_only_encrypted(): void
    {
        $user = $this->pendingUser();
        $this->from(self::SETTINGS)->post('/user/confirmed-two-factor-authentication', ['code' => Totp::code($user)])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $secret = Totp::secret($user);
        $codes = $user->recoveryCodes();
        $this->assertCount(8, $codes);

        $row = (array) DB::table('users')->where('id', $user->id)->first();
        $raw = json_encode($row, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($secret, $raw);
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $raw);
        }

        // Both columns hold ciphertext that decrypts with the app key.
        $this->assertSame($secret, decrypt($row['two_factor_secret']));
        $this->assertSame($codes, json_decode(decrypt($row['two_factor_recovery_codes']), true));

        // And neither ever leaves the model when it is serialised.
        $serialised = $user->toJson();
        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->toArray());
        $this->assertStringNotContainsString($row['two_factor_secret'], $serialised);
    }

    #[Group('req-nfr10')]
    public function test_nfr10_the_settings_views_have_no_inline_code_and_no_external_resources(): void
    {
        $files = File::allFiles(resource_path('views/settings'));
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file->getPathname());

            foreach (['<script', '<style', 'style=', '{!!', 'http://', 'https://', '//fonts.', '@import'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, $file->getFilename().' contains '.$forbidden);
            }
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** A signed-in user with a fresh password confirmation who has started setup through Fortify. */
    private function pendingUser(): User
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);

        $this->from(self::SETTINGS)->post('/user/two-factor-authentication')->assertRedirect(self::SETTINGS);

        return $user->refresh();
    }

    private function getSettings(): TestResponse
    {
        return $this->get(self::SETTINGS)->assertOk();
    }

    private function assertFormPosts(HTMLDocument $document, string $action, string $method): void
    {
        $form = null;

        foreach ($document->querySelectorAll('form[action="'.$action.'"]') as $candidate) {
            $spoofed = $candidate->querySelector('input[name="_method"]')?->getAttribute('value');

            if (strtoupper($spoofed ?? (string) $candidate->getAttribute('method')) === $method) {
                $form = $candidate;
            }
        }

        $this->assertInstanceOf(Element::class, $form, "A {$method} form to {$action}.");
        $this->assertSame('POST', strtoupper((string) $form->getAttribute('method')));
        $this->assertNotNull($form->querySelector('input[type="hidden"][name="_token"]'), "{$action}: CSRF token");
        $this->assertNotNull($form->querySelector('button[type="submit"]'), "{$action}: submit button");
    }

    private function assertProtectedPageHeaders(TestResponse $response): void
    {
        $this->assertContains('no-store', array_map('trim', explode(',', (string) $response->headers->get('Cache-Control'))));
        $this->assertSame(SecurityHeaders::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));

        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $this->assertSame($value, $response->headers->get($name), $name);
        }
    }

    /** No script, style element or style attribute; every URL is same-origin, except data: images. */
    private function assertNoInlineCodeAndOnlySameOriginOrDataImages(HTMLDocument $document): void
    {
        $this->assertCount(0, $document->querySelectorAll('script, style, [style]'));

        foreach ($document->querySelectorAll('[href], [src], [action]') as $element) {
            foreach (['href', 'src', 'action'] as $attribute) {
                $url = $element->getAttribute($attribute);

                if ($url === null) {
                    continue;
                }

                $allowed = str_starts_with($url, '#')
                    || (str_starts_with($url, '/') && ! str_starts_with($url, '//'))
                    || str_starts_with($url, rtrim((string) config('app.url'), '/').'/')
                    || $url === config('app.url')
                    || ($element->tagName === 'IMG' && $attribute === 'src' && str_starts_with($url, 'data:image/svg+xml;base64,'));

                $this->assertTrue($allowed, "{$attribute}=\"{$url}\" is not same-origin");
            }
        }
    }
}
