<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * Requirements 1.5 and 1.6: signing in with an email address and password (task 11b; design
 * "Traceability table" rows 1.5, 1.6).
 *
 * Every attempt comes from a fresh browser, so a redirect to /miners can only come from this
 * sign-in, never from a guard still holding an earlier user.
 */
final class SignInTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const PASSWORD = 'violet-anchor-47-maple';

    private const FAILED = 'These credentials do not match our records.';

    #[Group('req-1.5')]
    public function test_1_5_user_without_2fa_signs_in(): void
    {
        $this->useFileSessions();
        $erin = User::factory()->create(['name' => 'Erin Example', 'email' => 'erin@example.com', 'password' => self::PASSWORD])->fresh();
        $this->assertNull($erin->two_factor_secret, 'Precondition: no 2FA.');
        $this->assertNull($erin->two_factor_confirmed_at, 'Precondition: no 2FA.');

        $response = $this->signIn('erin@example.com', self::PASSWORD)
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('login.id');
        $this->assertAuthenticatedAs($erin);

        // Signed in for real: the session cookie alone opens the miner list in a new browser.
        $sessionId = $response->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($sessionId);

        $this->freshBrowser();
        $this->withCookie(config('session.cookie'), $sessionId)
            ->get(route('miners.index'))
            ->assertOk()
            ->assertSeeText('Erin Example');
        $this->assertAuthenticatedAs($erin);
    }

    /** The email address is matched as stored (lower-cased) whatever its letter case or surrounding spaces. */
    #[Group('req-1.5')]
    public function test_1_5_email_matched_in_any_letter_case(): void
    {
        $erin = User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);

        foreach (['Erin@Example.com', 'ERIN@EXAMPLE.COM', '  erin@example.com  '] as $email) {
            $this->signIn($email, self::PASSWORD)->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs($erin);
        }
    }

    /**
     * 2FA counts as enabled only once confirmed (Fortify "confirm" option): a user who started the
     * setup but never confirmed a code has no 2FA, and signs in with the password alone. Control: a
     * confirmed user is sent to the challenge instead and stays a guest.
     */
    #[Group('req-1.5')]
    public function test_1_5_user_with_unconfirmed_2fa_setup_signs_in_with_password_alone(): void
    {
        $unconfirmed = $this->enableTwoFactorFor(User::factory()->create(['email' => 'pending@example.com', 'password' => self::PASSWORD]), confirmed: false);
        $this->assertNotNull($unconfirmed->two_factor_secret, 'Precondition: setup started.');
        $this->assertNull($unconfirmed->two_factor_confirmed_at, 'Precondition: never confirmed.');

        $this->signIn('pending@example.com', self::PASSWORD)->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($unconfirmed);

        $confirmed = $this->enableTwoFactorFor(User::factory()->create(['email' => 'confirmed@example.com', 'password' => self::PASSWORD]));
        $this->assertNotNull($confirmed->two_factor_confirmed_at, 'Precondition: confirmed.');

        $this->signIn('confirmed@example.com', self::PASSWORD)->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    /**
     * Four ways to get the credentials wrong, compared with each other: the redirect, the flashed
     * error bag, and the sign-in page they lead to (with the echoed email address and the CSRF
     * token normalised) are identical. None signs anyone in.
     */
    #[Group('req-1.6')]
    public function test_1_6_wrong_password_and_unknown_email_get_identical_error(): void
    {
        User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);
        $this->enableTwoFactorFor(User::factory()->create(['email' => 'tfa@example.com', 'password' => self::PASSWORD]));

        $cases = [
            'registered email, wrong password' => ['erin@example.com', 'not-the-password-1'],
            'unknown email' => ['nobody@example.com', 'not-the-password-1'],
            "unknown email, another account's password" => ['someone@example.com', self::PASSWORD],
            'registered email with 2FA, wrong password' => ['tfa@example.com', 'not-the-password-1'],
        ];

        $outcomes = [];

        foreach ($cases as $label => [$email, $password]) {
            $redirect = $this->signIn($email, $password);
            $errors = $this->flashedErrors();
            $this->assertGuest();

            $this->freshBrowser();
            $page = $this->followingRedirects()->from(route('login'))->post(route('login.store'), ['email' => $email, 'password' => $password]);
            $this->followRedirects = false;
            $this->assertGuest();

            $outcomes[$label] = [
                'status' => $redirect->getStatusCode(),
                'location' => $redirect->headers->get('Location'),
                'errors' => $errors,
                'page status' => $page->getStatusCode(),
                'page' => $this->normalisedPage($page, $email),
            ];
        }

        $first = reset($outcomes);
        $this->assertSame(302, $first['status']);
        $this->assertSame(route('login'), $first['location']);
        $this->assertSame(['email' => [self::FAILED]], $first['errors']);
        $this->assertSame(200, $first['page status']);
        $this->assertStringContainsString(self::FAILED, $first['page'], 'The page shows the message.');

        foreach ($outcomes as $label => $outcome) {
            $this->assertSame($first, $outcome, "{$label}: the same response as \"".array_key_first($outcomes).'".');
        }
    }

    /** POST /login from a fresh browser, as a form on the sign-in page sends it. */
    private function signIn(string $email, string $password): TestResponse
    {
        $this->freshBrowser();

        return $this->from(route('login'))->post(route('login.store'), ['email' => $email, 'password' => $password]);
    }

    /** The page's HTML with the values that differ by design replaced: the echoed email and the CSRF token. */
    private function normalisedPage(TestResponse $page, string $email): string
    {
        $html = (string) $page->getContent();
        $token = (string) $this->app['session.store']->token();

        $this->assertNotSame('', $token);
        $this->assertStringContainsString(e(trim($email)), $html, 'The sign-in page keeps the email address typed.');

        return str_replace([$token, e(trim($email))], ['{csrf-token}', '{email}'], $html);
    }
}
