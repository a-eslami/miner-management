<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Dom\Element;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * 2FA setup on the settings page and Fortify's settings routes: QR code and secret text (2.1),
 * confirmation (2.2, 2.3), recovery codes (2.4), the recent password confirmation (2.11) and
 * encryption at rest (2.12). Design TS3 and the traceability rows 2.1-2.4, 2.11, 2.12 (task 12a).
 *
 * Every change goes through the real routes (two-factor.enable, .confirm, .disable,
 * .regenerate-recovery-codes); codes come from the fixed-clock engine.
 */
final class TwoFactorSetupTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorScenarios;

    /** auth.password_timeout: "within the last 15 minutes" (2.11). */
    private const PASSWORD_TIMEOUT = 900;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
    }

    #[Group('req-2.1')]
    public function test_2_1_setup_shows_qr_code_and_matching_secret_text(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);

        // Before setup starts there is neither a QR code nor a secret.
        $off = $this->document($this->get(self::SETTINGS)->assertOk());
        $this->assertNotNull($off->querySelector('[data-two-factor-state="off"]'));
        $this->assertNull($off->querySelector('img'));
        $this->assertNull($off->querySelector('[data-two-factor-secret]'));

        $this->from(self::SETTINGS)->post(route('two-factor.enable'))
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors();

        $user->refresh();
        $secret = Totp::secret($user);
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{16,}\z/', $secret, 'A base32 secret was generated.');

        $page = $this->document($this->get(self::SETTINGS)->assertOk());
        $pending = $page->querySelector('[data-two-factor-state="pending"]');
        $this->assertInstanceOf(Element::class, $pending);

        // The QR code: a data URI holding exactly the account's QR code SVG.
        $image = $pending->querySelector('img[data-two-factor-qr-code]');
        $this->assertInstanceOf(Element::class, $image);
        $prefix = 'data:image/svg+xml;base64,';
        $src = (string) $image->getAttribute('src');
        $this->assertStringStartsWith($prefix, $src);
        $svg = base64_decode(substr($src, strlen($prefix)), true);
        $this->assertIsString($svg, 'The data URI is valid base64.');
        $this->assertStringContainsString('<svg', $svg);
        $this->assertSame($user->twoFactorQrCodeSvg(), $svg);

        // The otpauth URL the QR code encodes carries the same secret, as the provider builds it.
        $url = $user->twoFactorQrCodeUrl();
        $this->assertStringStartsWith('otpauth://totp/', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame($secret, $query['secret'] ?? null);
        $this->assertSame(
            $this->app->make(TwoFactorAuthenticationProvider::class)->qrCodeUrl((string) config('app.name'), $user->email, $secret),
            $url,
        );

        // The same secret as text, grouped for reading.
        $text = trim((string) $pending->querySelector('[data-two-factor-secret]')?->textContent);
        $this->assertNotSame('', $text);
        $this->assertSame($secret, str_replace(' ', '', $text));

        // An authenticator app given the text produces codes that the setup accepts.
        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => Totp::codeForSecret(str_replace(' ', '', $text))])
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());
    }

    #[Group('req-2.2')]
    public function test_2_2_valid_code_enables_2fa(): void
    {
        $user = $this->startSetup();
        $this->assertNull($this->rawTwoFactorColumns($user)['two_factor_confirmed_at'], 'Not on before a code confirms it.');

        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => Totp::code($user)])
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'two-factor-authentication-confirmed');

        $user->refresh();
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertTrue($user->two_factor_confirmed_at->equalTo(now()));
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());
        $this->assertNotNull($this->document($this->get(self::SETTINGS)->assertOk())->querySelector('[data-two-factor-state="on"]'));

        // 2FA is on for the account: the next sign-in with the password stops at the challenge.
        $this->post('/logout');
        $this->freshBrowser();

        $this->submitPassword($user)->assertRedirect(self::CHALLENGE)->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'));
    }

    #[Group('req-2.3')]
    public function test_2_3_invalid_code_keeps_2fa_disabled_and_shows_error(): void
    {
        $user = $this->startSetup();
        $valid = Totp::code($user);

        $refused = [
            'a wrong code' => Totp::invalidCode($user),
            'an empty code' => '',
            'the first 5 digits of the valid code' => substr($valid, 0, 5),
            'the valid code with a 7th digit' => $valid.'0',
            'letters' => 'abcdef',
        ];

        foreach ($refused as $label => $code) {
            $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => $code])
                ->assertRedirect(self::SETTINGS)
                ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code' => self::INVALID_CODE_MESSAGE]);

            $this->assertNull($this->rawTwoFactorColumns($user)['two_factor_confirmed_at'], "Still off after {$label}.");
        }

        // The page shows the error next to the code field, still in the pending state.
        $response = $this->from(self::SETTINGS)->followingRedirects()
            ->post(route('two-factor.confirm'), ['code' => Totp::invalidCode($user)])
            ->assertOk();
        $page = $this->document($response);
        $this->assertNotNull($page->querySelector('[data-two-factor-state="pending"]'));
        $this->assertStringContainsString(self::INVALID_CODE_MESSAGE, (string) $page->querySelector('#code-error')?->textContent);
        $this->assertFalse($user->refresh()->hasEnabledTwoFactorAuthentication());

        // 2FA stayed off: the next sign-in with the password is not challenged.
        $this->post('/logout');
        $this->freshBrowser();

        $this->submitPassword($user)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('login.id'));

        // Control: the valid code still confirms, so the refusals above were about the code.
        $this->post('/logout');
        $this->freshBrowser();
        $this->actingWithRecentPassword($user->fresh());

        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => $valid])
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors();
        $this->assertNotNull($this->rawTwoFactorColumns($user)['two_factor_confirmed_at']);
    }

    #[Group('req-2.4')]
    public function test_2_4_recovery_codes_shown_after_enabling(): void
    {
        $user = $this->startSetup();
        $codes = $this->decryptedRecoveryCodes($user);

        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\z/', $code);
        }

        // Control: not shown while setup is pending, before 2FA is on.
        $pending = $this->get(self::SETTINGS)->assertOk();
        foreach ($codes as $code) {
            $pending->assertDontSee($code);
        }

        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => Totp::code($user)])
            ->assertSessionHasNoErrors();

        $page = $this->document($this->get(self::SETTINGS)->assertOk());
        $this->assertNotNull($page->querySelector('[data-two-factor-state="on"]'));

        $listed = array_map(
            static fn (Element $item): string => trim((string) $item->textContent),
            iterator_to_array($page->querySelectorAll('[data-recovery-codes] li')),
        );
        $this->assertSame($codes, $listed, 'All 8 stored codes are listed, in order.');
    }

    #[Group('req-2.11')]
    #[DataProvider('passwordConfirmations')]
    public function test_2_11_enable_requires_password_confirmation(?int $confirmedSecondsAgo, bool $allowed): void
    {
        $user = $this->createUser();
        $before = $this->rawTwoFactorColumns($user);
        $this->assertSame(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null], $before);

        $this->actAsUserWhoConfirmed($user, $confirmedSecondsAgo);
        $response = $this->from(self::SETTINGS)->post(route('two-factor.enable'));

        if (! $allowed) {
            $response->assertRedirect(route('password.confirm'));
            $this->assertSame($before, $this->rawTwoFactorColumns($user), 'Enable was refused: nothing written.');

            return;
        }

        $response->assertRedirect(self::SETTINGS)->assertSessionHas('status', 'two-factor-authentication-enabled');
        $after = $this->rawTwoFactorColumns($user);
        $this->assertNotNull($after['two_factor_secret']);
        $this->assertNotNull($after['two_factor_recovery_codes']);
        $this->assertNull($after['two_factor_confirmed_at']);
    }

    #[Group('req-2.11')]
    #[DataProvider('passwordConfirmations')]
    public function test_2_11_disable_requires_password_confirmation(?int $confirmedSecondsAgo, bool $allowed): void
    {
        $user = $this->createUserWithTwoFactor();
        $before = $this->rawTwoFactorColumns($user);
        $this->assertNotContains(null, $before, 'The user starts with 2FA on.');

        $this->actAsUserWhoConfirmed($user, $confirmedSecondsAgo);
        $response = $this->from(self::SETTINGS)->delete(route('two-factor.disable'));

        if (! $allowed) {
            $response->assertRedirect(route('password.confirm'));
            $this->assertSame($before, $this->rawTwoFactorColumns($user), 'Disable was refused: nothing changed.');

            return;
        }

        $response->assertRedirect(self::SETTINGS)->assertSessionHas('status', 'two-factor-authentication-disabled');
        $this->assertSame(
            ['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null],
            $this->rawTwoFactorColumns($user),
        );
    }

    #[Group('req-2.11')]
    #[DataProvider('passwordConfirmations')]
    public function test_2_11_regenerate_codes_requires_password_confirmation(?int $confirmedSecondsAgo, bool $allowed): void
    {
        $user = $this->createUserWithTwoFactor();
        $before = $this->rawTwoFactorColumns($user);
        $codes = $this->decryptedRecoveryCodes($user);

        $this->actAsUserWhoConfirmed($user, $confirmedSecondsAgo);
        $response = $this->from(self::SETTINGS)->post(route('two-factor.regenerate-recovery-codes'));

        if (! $allowed) {
            $response->assertRedirect(route('password.confirm'));
            $this->assertSame($before, $this->rawTwoFactorColumns($user), 'Regenerate was refused: nothing changed.');

            return;
        }

        $response->assertRedirect(self::SETTINGS)->assertSessionHas('status', 'recovery-codes-generated');
        $after = $this->rawTwoFactorColumns($user);
        $this->assertSame($before['two_factor_secret'], $after['two_factor_secret']);
        $this->assertSame($before['two_factor_confirmed_at'], $after['two_factor_confirmed_at']);
        $newCodes = $this->decryptedRecoveryCodes($user);
        $this->assertCount(8, $newCodes);
        $this->assertSame([], array_intersect($codes, $newCodes), 'Every code was replaced.');
    }

    /**
     * Seconds since the password was confirmed (null: never), and whether the 2FA change is allowed.
     * RequirePassword refuses when now - confirmed_at > auth.password_timeout, in Carbon time.
     *
     * @return array<string, array{0: ?int, 1: bool}>
     */
    public static function passwordConfirmations(): array
    {
        return [
            'never confirmed' => [null, false],
            'confirmed 15 minutes and 1 second ago' => [self::PASSWORD_TIMEOUT + 1, false],
            'confirmed exactly 15 minutes ago' => [self::PASSWORD_TIMEOUT, true],
            'confirmed just now' => [0, true],
        ];
    }

    #[Group('req-2.11')]
    public function test_2_11_wrong_password_at_confirmation_leaves_no_timestamp(): void
    {
        $user = $this->createUserWithTwoFactor();
        $before = $this->rawTwoFactorColumns($user);
        $this->actingAs($user);

        $this->from('/user/confirm-password')->post('/user/confirm-password', ['password' => 'not-the-password-0000'])
            ->assertRedirect('/user/confirm-password')
            ->assertSessionHasErrors('password');
        $this->assertFalse(session()->has('auth.password_confirmed_at'), 'A wrong password confirms nothing.');

        $this->from(self::SETTINGS)->delete(route('two-factor.disable'))->assertRedirect(route('password.confirm'));
        $this->from(self::SETTINGS)->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(route('password.confirm'));
        $this->assertSame($before, $this->rawTwoFactorColumns($user));

        // Control: the right password sets the timestamp (Carbon time) and the change goes through.
        $this->from('/user/confirm-password')->post('/user/confirm-password', ['password' => self::PASSWORD])
            ->assertSessionHasNoErrors();
        $this->assertSame(now()->unix(), session('auth.password_confirmed_at'));

        $this->from(self::SETTINGS)->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(self::SETTINGS);
        $this->assertNotSame($before['two_factor_recovery_codes'], $this->rawTwoFactorColumns($user)['two_factor_recovery_codes']);
    }

    #[Group('req-2.12')]
    public function test_2_12_secret_and_recovery_codes_encrypted_at_rest(): void
    {
        // Setup started: the secret and the first codes exist.
        $user = $this->startSetup();
        $this->assertStoredOnlyEncrypted($user, 'after enabling');

        $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => Totp::code($user)])
            ->assertSessionHasNoErrors();
        $this->assertStoredOnlyEncrypted($user, 'after confirming');

        $previous = $this->decryptedRecoveryCodes($user);
        $this->from(self::SETTINGS)->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(self::SETTINGS);
        $this->assertNotSame($previous, $this->decryptedRecoveryCodes($user));
        $this->assertStoredOnlyEncrypted($user, 'after regenerating');

        // A recovery code used at sign-in is replaced by a new one: stored encrypted too.
        $codes = $this->decryptedRecoveryCodes($user);
        $this->post('/logout');
        $this->freshBrowser();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['recovery_code' => $codes[0]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains($codes[0], $this->decryptedRecoveryCodes($user));
        $this->assertStoredOnlyEncrypted($user, 'after a recovery code was replaced');

        // Neither column ever leaves the model when it is serialised.
        $fresh = $user->fresh();
        $this->assertArrayNotHasKey('two_factor_secret', $fresh->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $fresh->toArray());
        $json = $fresh->toJson();
        $raw = $this->rawTwoFactorColumns($user);
        $this->assertStringNotContainsString((string) $raw['two_factor_secret'], $json);
        $this->assertStringNotContainsString((string) $raw['two_factor_recovery_codes'], $json);
        $this->assertStringNotContainsString(Totp::secret($user), $json);
    }

    // ---------------------------------------------------------------------------------------------

    /** A signed-in user with a fresh password confirmation who has pressed "Enable" (setup pending). */
    private function startSetup(): User
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);

        $this->from(self::SETTINGS)->post(route('two-factor.enable'))
            ->assertRedirect(self::SETTINGS)
            ->assertSessionHasNoErrors();

        return $user->refresh();
    }

    /** Sign in as the user, with the password confirmed that many seconds ago (null: never), in Carbon time. */
    private function actAsUserWhoConfirmed(User $user, ?int $secondsAgo): void
    {
        $this->assertSame(self::PASSWORD_TIMEOUT, config('auth.password_timeout'), 'The window is 15 minutes.');

        $this->actingAs($user);

        if ($secondsAgo !== null) {
            $this->withSession(['auth.password_confirmed_at' => now()->unix() - $secondsAgo]);
        }
    }

    /** @return list<string> the recovery codes, decrypted from the raw column */
    private function decryptedRecoveryCodes(User $user): array
    {
        $raw = $this->rawTwoFactorColumns($user)['two_factor_recovery_codes'];
        $this->assertIsString($raw);

        $codes = json_decode(Fortify::currentEncrypter()->decrypt($raw), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($codes);

        return $codes;
    }

    /**
     * The users row holds the secret and the codes only as ciphertext that decrypts with the app
     * key, and no table anywhere in the database holds either in plain text.
     */
    private function assertStoredOnlyEncrypted(User $user, string $stage): void
    {
        $secret = Totp::secret($user);
        $codes = $this->decryptedRecoveryCodes($user);
        $this->assertCount(8, $codes, $stage);

        $raw = $this->rawTwoFactorColumns($user);
        $rawSecret = $raw['two_factor_secret'];
        $rawCodes = $raw['two_factor_recovery_codes'];
        $this->assertIsString($rawSecret, $stage);
        $this->assertIsString($rawCodes, $stage);

        $this->assertNotSame($secret, $rawSecret, $stage);
        $this->assertStringNotContainsString($secret, $rawSecret, $stage);
        $this->assertStringNotContainsString($secret, $rawCodes, $stage);

        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $rawCodes, $stage);
            $this->assertStringNotContainsString($code, $rawSecret, $stage);
        }

        // The ciphertext round-trips with the application key.
        $this->assertSame($secret, decrypt($rawSecret), $stage);
        $this->assertSame($codes, json_decode(decrypt($rawCodes), true), $stage);

        // Nowhere else either: every table, including the cache table of the replay guard.
        $tables = DB::table('sqlite_master')->where('type', 'table')->pluck('name');
        $this->assertContains('users', $tables->all());

        foreach ($tables as $table) {
            $dump = json_encode(DB::table($table)->get()->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            $this->assertStringNotContainsString($secret, $dump, "{$stage}: table {$table} holds the plain secret.");

            foreach ($codes as $code) {
                $this->assertStringNotContainsString($code, $dump, "{$stage}: table {$table} holds a plain recovery code.");
            }
        }
    }
}
