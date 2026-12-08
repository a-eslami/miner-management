<?php

namespace Tests\Feature\TwoFactor;

use App\Models\Miner;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Laravel\Fortify\RecoveryCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Auth\ProtectedPages;
use Tests\Support\RouteInventory;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Signing in to an account with 2FA: the password alone leads to the challenge (2.5), a pending
 * sign-in opens no signed-in page (2.6), and invalid codes are refused (2.7). Design TS3 and the
 * traceability rows 2.5-2.7 (task 12a).
 *
 * Every sign-in starts with the real POST /login. The challenge allows 5 attempts a minute per
 * pending sign-in (2.10), so no test makes more than 5 for one account: the refusals asserted
 * here are never the limiter's 429.
 */
final class TwoFactorChallengeTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorScenarios;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
    }

    #[Group('req-2.5')]
    public function test_2_5_password_alone_leads_to_challenge_not_sign_in(): void
    {
        $user = $this->createUserWithTwoFactor();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());

        $this->submitPassword($user)
            ->assertRedirect(self::CHALLENGE)
            ->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'), 'The sign-in waits for the second factor.');

        // The challenge asks for a TOTP code or, as the alternative, a recovery code.
        $page = $this->document($this->get(self::CHALLENGE)->assertOk());
        $this->assertGuest();
        $codeForm = $this->challengeFormWith($page, 'code');
        $this->assertSame('one-time-code', $codeForm->querySelector('input[name="code"]')?->getAttribute('autocomplete'));
        $this->challengeFormWith($page, 'recovery_code');

        // Either factor completes the sign-in: a TOTP code here ...
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);

        // ... or a recovery code, in another browser.
        $this->post('/logout');
        $this->freshBrowser();
        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->postTwoFactorChallenge(['recovery_code' => $user->recoveryCodes()[0]])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);

        // Control: the same password without 2FA signs in at once, so the challenge is due to 2FA.
        $this->post('/logout');
        $this->freshBrowser();
        $plain = $this->createUser('omar@example.com');
        $this->submitPassword($plain)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($plain);
        $this->assertNull(session('login.id'));
    }

    #[Group('req-2.6')]
    public function test_2_6_pending_sign_in_cannot_open_protected_pages(): void
    {
        // The pinned set of signed-in pages (1.10), plus every other GET route behind `auth`.
        $this->assertSame(ProtectedPages::PAGES, ProtectedPages::names(ProtectedPages::pages()));
        $getRoutes = ProtectedPages::allGetRoutes();
        $expected = array_merge(ProtectedPages::PAGES, ProtectedPages::NON_PAGES);
        sort($expected);
        $this->assertSame($expected, ProtectedPages::names($getRoutes));

        $user = $this->createUserWithTwoFactor();
        $miner = Miner::factory()->for($user)->create(['name' => 'Rig Pending-42']);
        $ids = ['miner' => $miner->id, 'user' => $user->id];
        $before = $this->rawTwoFactorColumns($user);

        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        // Same browser throughout: the pending sign-in stays in this session.
        foreach ($getRoutes as $route) {
            $url = ProtectedPages::url($route, $ids);

            $response = $this->get($url);

            $response->assertRedirect(route('login'));
            $this->assertGuest();
            $this->assertSame($user->id, session('login.id'), "{$url}: the sign-in is still pending.");
            $this->assertStringNotContainsString($miner->name, (string) $response->getContent(), "{$url}: no miner data.");
        }

        // Nor can it change anything behind `auth`.
        $stateChanging = RouteInventory::stateChanging()
            ->filter(static fn (Route $route): bool => RouteInventory::hasMiddleware($route, AuthenticatesRequests::class));
        $this->assertNotEmpty($stateChanging);

        foreach ($stateChanging as $route) {
            $url = ProtectedPages::url($route, $ids);
            $method = strtolower(collect($route->methods())->first(
                static fn (string $method): bool => in_array($method, RouteInventory::STATE_CHANGING_METHODS, true),
            ));

            $this->{$method}($url)->assertRedirect(route('login'));
            $this->assertGuest();
        }

        $this->assertSame($before, $this->rawTwoFactorColumns($user), '2FA settings unchanged.');
        $this->assertSame($miner->pool_url, $miner->fresh()->pool_url, 'Miner unchanged.');
        $this->assertSame(1, $user->miners()->count());

        // Control: the pending sign-in is live; a valid code completes it (to the last URL asked
        // for, Laravel's intended URL), and then the same pages open.
        $intended = (string) session('url.intended');
        $this->assertNotSame('', $intended);
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect($intended);
        $this->assertAuthenticatedAs($user);

        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);

        foreach (ProtectedPages::pages() as $route) {
            $url = ProtectedPages::url($route, $ids);
            $this->assertSame(200, $this->get($url)->getStatusCode(), "{$url}: opens once signed in.");
        }
    }

    #[Group('req-2.7')]
    #[DataProvider('invalidSecondFactors')]
    public function test_2_7_invalid_totp_or_recovery_code_refused(string $field, string $case): void
    {
        $user = $this->createUserWithTwoFactor();
        $other = $this->createUserWithTwoFactor('lena@example.com');
        $ownCodes = $this->rawTwoFactorColumns($user)['two_factor_recovery_codes'];
        $otherCodes = $this->rawTwoFactorColumns($other)['two_factor_recovery_codes'];

        $value = $this->invalidValue($case, $user, $other);

        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);

        $this->postTwoFactorChallenge([$field => $value])
            ->assertRedirect(self::CHALLENGE)
            ->assertSessionHasErrors([
                $field => $field === 'code' ? self::INVALID_CODE_MESSAGE : self::INVALID_RECOVERY_CODE_MESSAGE,
            ]);

        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'), 'The sign-in is still pending, not completed.');
        $this->get('/miners')->assertRedirect(route('login'));
        $this->assertGuest();

        // A refused code consumes no recovery code, of this user or of anyone else.
        $this->assertSame($ownCodes, $this->rawTwoFactorColumns($user)['two_factor_recovery_codes']);
        $this->assertSame($otherCodes, $this->rawTwoFactorColumns($other)['two_factor_recovery_codes']);

        // Control: the valid code completes the same pending sign-in.
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }

    /** @return array<string, array{0: string, 1: string}> field, case */
    public static function invalidSecondFactors(): array
    {
        return [
            'wrong 6-digit code' => ['code', 'wrong'],
            '5 digits of the valid code' => ['code', 'five-digits'],
            'valid code plus a 7th digit' => ['code', 'seven-digits'],
            'letters' => ['code', 'letters'],
            'empty code' => ['code', 'empty'],
            'unknown recovery code' => ['recovery_code', 'unknown'],
            "another user's recovery code" => ['recovery_code', 'other-users'],
        ];
    }

    // ---------------------------------------------------------------------------------------------

    private function invalidValue(string $case, User $user, User $other): string
    {
        $valid = Totp::code($user);
        $ownCodes = $user->recoveryCodes();

        $value = match ($case) {
            'wrong' => Totp::invalidCode($user),
            'five-digits' => substr($valid, 0, 5),
            'seven-digits' => $valid.'0',
            'letters' => 'abcdef',
            'empty' => '',
            'unknown' => RecoveryCode::generate(),
            'other-users' => $other->recoveryCodes()[0],
        };

        if (in_array($case, ['unknown', 'other-users'], true)) {
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\z/', $value, 'Well-formed.');
            $this->assertNotContains($value, $ownCodes, 'Not one of this user\'s codes.');
        }

        return $value;
    }

    /** The form posting to the challenge route that has the named input, with a CSRF token. */
    private function challengeFormWith(HTMLDocument $page, string $field): Element
    {
        foreach ($page->querySelectorAll('form[action="'.route('two-factor.login.store').'"]') as $form) {
            if ($form->querySelector('input[name="'.$field.'"]') !== null) {
                $this->assertSame('POST', strtoupper((string) $form->getAttribute('method')));
                $this->assertNotNull($form->querySelector('input[type="hidden"][name="_token"]'));
                $this->assertNotNull($form->querySelector('button[type="submit"]'));
                $this->assertNotNull($page->querySelector('label[for="'.$field.'"]'), "{$field}: labelled");

                return $form;
            }
        }

        $this->fail("The challenge page has a form with a {$field} input.");
    }
}
