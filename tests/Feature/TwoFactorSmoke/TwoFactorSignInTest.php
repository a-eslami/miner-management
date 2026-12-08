<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task 6: signing in to an account with 2FA through Fortify's challenge, with codes from the
 * fixed-clock engine, and the TOTP replay guard (2.5-2.9, 10.3; ADR-30).
 *
 * Every sign-in starts with the real POST /login. A "second sign-in" is a new browser
 * (freshBrowser()): new session, new guard. The challenge allows 5 attempts a minute per pending
 * sign-in (2.10), so no test makes more than 5 for one account.
 */
final class TwoFactorSignInTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private const INVALID_CODE_MESSAGE = 'The provided two factor authentication code was invalid.';

    private const INVALID_RECOVERY_CODE_MESSAGE = 'The provided two factor recovery code was invalid.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    #[Group('req-2.5')]
    #[Group('req-2.6')]
    public function test_2_5_2_6_password_alone_leads_to_the_challenge_and_no_signed_in_page_opens(): void
    {
        $user = $this->createUserWithTwoFactor();

        $this->signInWithPassword($user);
        $this->assertSame($user->id, session('login.id'), 'Fortify holds the pending sign-in.');

        $page = $this->get('/two-factor-challenge')->assertOk()->assertSeeText('Two-factor authentication');
        $page->assertSee('autocomplete="one-time-code"', false);

        // 2.6: every page behind `auth` sends the pending sign-in to the sign-in page.
        $protected = RouteInventory::authenticated()
            ->filter(static fn (Route $route): bool => in_array('GET', $route->methods(), true) && $route->parameterNames() === [])
            ->map(static fn (Route $route): string => '/'.ltrim($route->uri(), '/'));
        $this->assertContains('/miners', $protected->all());
        $this->assertContains('/settings/two-factor', $protected->all());

        foreach ($protected as $uri) {
            $this->get($uri)->assertRedirect('/login');
            $this->assertGuest();
        }

        $this->post('/user/two-factor-authentication')->assertRedirect('/login');
        $this->delete('/user/two-factor-authentication')->assertRedirect('/login');
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());

        // The pending sign-in is still there: a valid code completes it, and leads to the last
        // protected page asked for (Laravel's intended URL), here the last one of the loop.
        $intended = (string) session('url.intended');
        $this->assertSame(url($protected->last()), $intended);
        $this->challenge(['code' => Totp::code($user)])->assertRedirect($intended);
        $this->assertAuthenticatedAs($user);
    }

    /**
     * The task's "done when": the backend signs in through the challenge with a code from the
     * fixed-clock engine, and the same code is refused on a second sign-in (2.8, 10.3).
     */
    #[Group('req-2.8')]
    #[Group('req-10.3')]
    public function test_2_8_a_code_that_signed_in_once_is_refused_on_a_second_sign_in(): void
    {
        $user = $this->createUserWithTwoFactor();
        $code = Totp::code($user);

        $this->signInWithPassword($user);
        $this->challenge(['code' => $code])->assertRedirect('/miners')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->get('/miners')->assertOk();

        // A second sign-in in another browser, in the same 30-second step, with the same code.
        $this->freshBrowser();
        $this->signInWithPassword($user);
        $this->challenge(['code' => $code])
            ->assertRedirect('/two-factor-challenge')
            ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        $this->assertGuest();
        $this->get('/miners')->assertRedirect('/login');

        // Still refused a step later, while the code is inside the window (previous step).
        $this->engine->advance();
        $this->challenge(['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();

        // The code of that later step is accepted.
        $this->challenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Fortify's own provider stored the CURRENT step under md5(code), so a next-step code could be
     * used again (TH15). The guard stores the step the code MATCHED (10.3).
     */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_a_next_step_code_accepted_once_is_refused_again_after_the_clock_reaches_its_step(): void
    {
        $user = $this->createUserWithTwoFactor();
        $secret = Totp::secret($user);
        $step = $this->engine->step();
        $next = Totp::codeAtStep($secret, $step + 1);

        // Accepted at step N: the window includes N + 1.
        $this->signInWithPassword($user);
        $this->challenge(['code' => $next])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);

        // Refused again in step N.
        $this->freshBrowser();
        $this->signInWithPassword($user);
        $this->challenge(['code' => $next])->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        $this->assertGuest();

        // Refused in step N + 1, where it is the current code, and so is the earlier step's code.
        $this->engine->advance();
        $this->travel(30)->seconds();
        $this->assertSame($next, Totp::code($user));
        $this->challenge(['code' => $next])->assertSessionHasErrors('code');
        $this->challenge(['code' => Totp::codeAtStep($secret, $step)])->assertSessionHasErrors('code');
        $this->assertGuest();

        // A later step's code is accepted (5th attempt: within the per-minute limit of 2.10).
        $this->challenge(['code' => Totp::codeAtStep($secret, $step + 2)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /** The code that confirmed setup is recorded too: it cannot then be used to sign in. */
    #[Group('req-10.3')]
    #[Group('req-2.2')]
    public function test_10_3_the_code_that_confirmed_setup_cannot_sign_in(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user);
        $this->from('/settings/two-factor')->post('/user/two-factor-authentication')->assertSessionHasNoErrors();

        $code = Totp::code($user);
        $this->from('/settings/two-factor')->post('/user/confirmed-two-factor-authentication', ['code' => $code])
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());

        $this->post('/logout')->assertRedirect('/');
        $this->freshBrowser();

        $this->signInWithPassword($user);
        $this->challenge(['code' => $code])->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        $this->assertGuest();

        $this->engine->advance();
        $this->challenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    #[Group('req-2.7')]
    public function test_2_7_an_invalid_code_or_recovery_code_is_refused(): void
    {
        $user = $this->createUserWithTwoFactor();
        $this->signInWithPassword($user);

        $this->challenge(['code' => Totp::invalidCode($user)])
            ->assertRedirect('/two-factor-challenge')
            ->assertSessionHasErrors(['code' => self::INVALID_CODE_MESSAGE]);
        $this->assertGuest();

        // Followed to the challenge page, which shows the error, opens the recovery code form and
        // refills nothing. (Not asserted on the session first: a second restart of the same store
        // empties the JSON-serialised error bag, see Tests\TestCase::flashedErrors().)
        $response = $this->followingRedirects()
            ->challenge(['recovery_code' => 'abcde12345-fghij67890'])
            ->assertOk();
        $this->assertGuest();

        $document = $this->document($response);
        $this->assertStringContainsString(self::INVALID_RECOVERY_CODE_MESSAGE, (string) $document->querySelector('#recovery_code-error')?->textContent);
        $this->assertSame('true', $document->querySelector('input#recovery_code')?->getAttribute('aria-invalid'));
        $this->assertTrue((bool) $document->querySelector('details')?->hasAttribute('open'));
        $this->assertNotNull($document->querySelector('#error-summary a[href="#recovery_code"]'));
        $this->assertSame('', (string) $document->querySelector('input#recovery_code')?->getAttribute('value'));

        $this->challenge(['code' => ''])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    #[Group('req-2.9')]
    public function test_2_9_a_recovery_code_signs_in_once(): void
    {
        $user = $this->createUserWithTwoFactor();
        $codes = $user->recoveryCodes();
        $this->assertCount(8, $codes);

        $this->signInWithPassword($user);
        $this->challenge(['recovery_code' => $codes[0]])->assertRedirect('/miners')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);

        $remaining = $user->refresh()->recoveryCodes();
        $this->assertCount(8, $remaining, 'Fortify replaces the used code with a new one.');
        $this->assertNotContains($codes[0], $remaining);
        $this->assertSame(array_slice($codes, 1), array_values(array_intersect($remaining, $codes)), 'The other codes still work.');

        $this->freshBrowser();
        $this->signInWithPassword($user);
        $this->challenge(['recovery_code' => $codes[0]])
            ->assertRedirect('/two-factor-challenge')
            ->assertSessionHasErrors(['recovery_code' => self::INVALID_RECOVERY_CODE_MESSAGE]);
        $this->assertGuest();

        $this->challenge(['recovery_code' => $codes[1]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /** Fortify challenges only confirmed 2FA (confirm = true): a pending setup signs in directly. */
    #[Group('req-2.5')]
    public function test_2_5_a_setup_that_was_never_confirmed_does_not_challenge(): void
    {
        $user = $this->createUser();
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();

        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect('/miners');
        $this->assertAuthenticatedAs(User::query()->findOrFail($user->id));
    }
}
