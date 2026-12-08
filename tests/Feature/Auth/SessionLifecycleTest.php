<?php

namespace Tests\Feature\Auth;

use App\Models\Miner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * Requirements 1.8 and 1.9: a new session identifier at sign-in, and an old session cookie that
 * grants nothing after sign-out (task 11b; design TS1 "Session cookie and state" and "Traceability
 * table" rows 1.8, 1.9).
 *
 * Sessions use the runtime driver, file (ADR-15), in a per-test directory. Each request comes from
 * a new browser that holds only the cookies the test gives it (browser()), as a separate PHP
 * process would see it. Every "no access" check has a positive control with the same cookie path.
 */
final class SessionLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const PASSWORD = 'violet-anchor-47-maple';

    private string $sessionDirectory;

    private string $cookie;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionDirectory = $this->useFileSessions();
        $this->cookie = (string) config('session.cookie');
    }

    #[Group('req-1.8')]
    public function test_1_8_sign_in_issues_new_session_id(): void
    {
        $erin = User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);

        $before = $this->sessionId($this->browser()->get(route('login'))->assertOk());
        $this->assertFileExists($this->sessionDirectory.'/'.$before);

        // Control: the server takes the cookie the browser sends; a failed sign-in keeps its ID.
        $afterFailure = $this->sessionId($this->browser($before)
            ->post(route('login.store'), ['email' => 'erin@example.com', 'password' => 'not-the-password'])
            ->assertRedirect());
        $this->assertSame($before, $afterFailure, 'Control: a failed sign-in keeps the session ID.');
        $this->assertGuest();

        $after = $this->sessionId($this->browser($before)
            ->post(route('login.store'), ['email' => 'erin@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('miners.index')));
        $this->assertAuthenticatedAs($erin);
        $this->assertNotSame($before, $after, 'Sign-in issues a new session ID.');

        $this->assertSignedInWith($after, $erin);
        $this->assertNotSignedInWith($before, 'The pre-sign-in ID grants nothing (session fixation).');
    }

    /** Registering signs the new user in (1.1), so it issues a new session ID too. */
    #[Group('req-1.8')]
    public function test_1_8_registration_issues_new_session_id(): void
    {
        $before = $this->sessionId($this->browser()->get(route('register'))->assertOk());

        $after = $this->sessionId($this->browser($before)->post(route('register.store'), [
            'name' => 'Rita Example',
            'email' => 'rita@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('miners.index')));
        $rita = User::query()->sole();
        $this->assertAuthenticatedAs($rita);
        $this->assertNotSame($before, $after, 'Registration issues a new session ID.');

        $this->assertSignedInWith($after, $rita);
        $this->assertNotSignedInWith($before, 'The pre-registration ID grants nothing.');
    }

    /**
     * With 2FA the sign-in completes at the challenge: the session that held the pending sign-in
     * is replaced there. The password step alone signs nobody in.
     */
    #[Group('req-1.8')]
    public function test_1_8_two_factor_sign_in_issues_new_session_id(): void
    {
        $engine = $this->useFixedTwoFactorClock();
        $tara = $this->enableTwoFactorFor(User::factory()->create(['email' => 'tara@example.com', 'password' => self::PASSWORD]));

        $before = $this->sessionId($this->browser()->get(route('login'))->assertOk());

        $pending = $this->sessionId($this->browser($before)
            ->post(route('login.store'), ['email' => 'tara@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('two-factor.login')));
        $this->assertGuest();
        $this->assertNotSignedInWith($pending, 'A pending sign-in grants nothing.');

        $after = $this->sessionId($this->browser($pending)
            ->post(route('two-factor.login.store'), ['code' => Totp::code($tara, $engine)])
            ->assertRedirect(route('miners.index')));
        $this->assertAuthenticatedAs($tara);
        $this->assertNotSame($pending, $after, 'Completing the challenge issues a new session ID.');
        $this->assertNotSame($before, $after);

        $this->assertSignedInWith($after, $tara);
        $this->assertNotSignedInWith($pending, 'The ID that held the pending sign-in grants nothing.');
        $this->assertNotSignedInWith($before, 'The pre-sign-in ID grants nothing.');
    }

    #[Group('req-1.9')]
    public function test_1_9_old_session_cookie_grants_no_access_after_sign_out(): void
    {
        $erin = User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);
        $miner = Miner::factory()->for($erin)->create();

        $signedIn = $this->sessionId($this->browser()
            ->post(route('login.store'), ['email' => 'erin@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('miners.index')));

        // Control: before sign-out, the cookie alone gets past the sign-in check on every protected
        // page (the 2FA settings page then asks to confirm the password: a 302, but not to /login).
        foreach ($this->protectedPageUrls($erin, $miner) as $name => $url) {
            $response = $this->browser($signedIn)->get($url);
            $expected = $name === 'settings.two-factor' ? route('password.confirm') : null;

            if ($expected === null) {
                $this->assertSame(200, $response->getStatusCode(), "Control: {$url} opens before sign-out.");
            } else {
                $response->assertRedirect($expected);
            }
            $this->assertAuthenticatedAs($erin);
        }

        $afterSignOut = $this->sessionId($this->browser($signedIn)->post(route('logout'))->assertRedirect('/'));
        $this->assertGuest();
        $this->assertNotSame($signedIn, $afterSignOut, 'Sign-out moves the browser to a new session.');
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$signedIn, 'The signed-in session is destroyed on the server.');

        foreach ($this->protectedPageUrls($erin, $miner) as $url) {
            $this->browser($signedIn)->get($url)->assertRedirect(route('login'));
            $this->assertGuest();
        }

        $this->assertNotSignedInWith($afterSignOut, 'The session given at sign-out grants nothing either.');
    }

    /**
     * Fortify's sign-in also takes a "remember" field (the form does not offer it). The app ignores
     * it (IgnoreRememberMe, task 10b), so a browser that sends it gets no remember-me cookie and
     * holds only the session cookie; after sign-out that old session cookie still grants nothing.
     * Control: before sign-out, the session cookie alone opens the miner list.
     */
    #[Group('req-1.9')]
    public function test_1_9_old_session_cookie_grants_nothing_after_sign_out_with_remember_requested(): void
    {
        $erin = User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);
        $recaller = $this->app['auth']->guard('web')->getRecallerName();

        $response = $this->browser()
            ->post(route('login.store'), ['email' => 'erin@example.com', 'password' => self::PASSWORD, 'remember' => '1'])
            ->assertRedirect(route('miners.index'));
        $signedIn = $this->sessionId($response);
        $this->assertNull($response->getCookie($recaller), 'remember=1 is harmless: no remember-me cookie is issued.');

        $this->assertSignedInWith($signedIn, $erin);

        $afterSignOut = $this->sessionId($this->browser($signedIn)->post(route('logout'))->assertRedirect('/'));
        $this->assertGuest();
        $this->assertNotSame($signedIn, $afterSignOut, 'Sign-out moves the browser to a new session.');
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$signedIn, 'The signed-in session is destroyed on the server.');

        $this->assertNotSignedInWith($signedIn, 'The old session cookie grants nothing after sign-out.');
        $this->assertNotSignedInWith($afterSignOut, 'The session given at sign-out grants nothing either.');
    }

    /**
     * A new browser: the full in-memory reset (freshBrowser()), and no cookies or headers but the
     * session cookie, when given.
     */
    private function browser(?string $sessionId = null): static
    {
        $this->freshBrowser();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

        return $sessionId === null ? $this : $this->withCookie($this->cookie, $sessionId);
    }

    /** The session ID the response gave the browser. */
    private function sessionId(TestResponse $response): string
    {
        $id = $response->getCookie($this->cookie)?->getValue();
        $this->assertIsString($id, 'The response sets the session cookie.');
        $this->assertSame(40, strlen($id));

        return $id;
    }

    private function assertSignedInWith(string $sessionId, User $user): void
    {
        $this->browser($sessionId)->get(route('miners.index'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    private function assertNotSignedInWith(string $sessionId, string $message): void
    {
        $response = $this->browser($sessionId)->get(route('miners.index'));

        $this->assertTrue($response->isRedirect(route('login')), $message);
        $this->assertGuest();
    }

    /** @return array<string, string> route name => URL of every protected page, with real IDs */
    private function protectedPageUrls(User $owner, Miner $miner): array
    {
        $urls = [];

        foreach (ProtectedPages::pages() as $route) {
            $urls[(string) $route->getName()] = ProtectedPages::url($route, ['miner' => $miner->id, 'user' => $owner->id]);
        }

        $this->assertSame(ProtectedPages::PAGES, array_keys($this->sortedByKey($urls)), 'Every protected page is covered.');

        return $urls;
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function sortedByKey(array $values): array
    {
        ksort($values);

        return $values;
    }
}
