<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * NFR-1c: session cookies are HttpOnly and SameSite=Lax (task 11c; design TS1 "Session cookie and
 * state", TS6 NFR-1c, TS8 4; traceability row NFR-1c).
 *
 * Checked on the cookie the browser actually receives: with the runtime driver, file (ADR-15),
 * and with the array driver the suite defaults to (both send a cookie in Laravel 13.45). Only the
 * session cookie is in scope: XSRF-TOKEN is readable by scripts by design and holds no session.
 */
final class SessionCookieTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'violet-anchor-47-maple';

    #[Group('req-nfr1')]
    #[Group('req-nfr1c')]
    public function test_nfr1_session_cookie_httponly_samesite_lax(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));

        $this->useFileSessions();
        $this->assertSame('file', config('session.driver'));

        $this->assertSessionCookieFlags($this->get(route('login'))->assertOk(), 'GET /login');
    }

    /** The cookie keeps its flags when sign-in and registration issue a new session. */
    #[Group('req-nfr1')]
    #[Group('req-nfr1c')]
    public function test_nfr1_session_cookie_flags_kept_after_sign_in_and_registration(): void
    {
        $this->useFileSessions();
        $user = User::factory()->create(['email' => 'cookie@example.com', 'password' => self::PASSWORD]);

        $signIn = $this->post(route('login.store'), ['email' => 'cookie@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertSessionCookieFlags($signIn, 'POST /login');

        $this->startNewBrowserRequest();
        $this->assertSessionCookieFlags($this->actingAs($user)->get(route('miners.index'))->assertOk(), 'GET /miners signed in');

        $this->freshBrowser();
        $this->assertSessionCookieFlags($this->post(route('register.store'), [
            'name' => 'Cookie Example',
            'email' => 'cookie-2@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('miners.index')), 'POST /register');
    }

    /** TS8 4: the array driver the suite defaults to sends the cookie too, with the same flags. */
    #[Group('req-nfr1')]
    #[Group('req-nfr1c')]
    public function test_nfr1_session_cookie_flags_with_array_driver(): void
    {
        $this->assertSame('array', config('session.driver'));

        $this->assertSessionCookieFlags($this->get(route('login'))->assertOk(), 'GET /login (array driver)');
    }

    private function assertSessionCookieFlags(TestResponse $response, string $label): void
    {
        $cookie = $response->getCookie((string) config('session.cookie'), decrypt: false);

        $this->assertInstanceOf(Cookie::class, $cookie, "{$label}: the response sets the session cookie.");
        $this->assertTrue($cookie->isHttpOnly(), "{$label}: HttpOnly.");
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite(), "{$label}: SameSite=Lax.");
        $this->assertSame('/', $cookie->getPath(), "{$label}: one cookie for the whole site.");

        // As the header the browser parses: the flags are written out.
        $header = collect($response->headers->all('set-cookie'))
            ->first(static fn (string $line): bool => str_starts_with($line, config('session.cookie').'='));
        $this->assertIsString($header, "{$label}: Set-Cookie header.");
        $this->assertMatchesRegularExpression('/;\s*httponly(;|$)/i', $header, $label);
        $this->assertMatchesRegularExpression('/;\s*samesite=lax(;|$)/i', $header, $label);
    }
}
