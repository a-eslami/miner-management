<?php

namespace Tests\Feature\Baseline;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 4: the SecurityHeaders middleware (NFR-2, NFR-10) on pages, redirects and error responses.
 * The traceability tests over every real route come in task 11.
 */
final class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    /** NFR-10 as the brief states it; pinned here so a change to the constant shows up. */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function () {
            Route::get('/__baseline/page', fn () => '<!DOCTYPE html><html lang="en"><title>Page</title><p>page</p></html>')
                ->name('baseline.page');
            Route::get('/__baseline/redirect', fn () => redirect('/__baseline/page'))->name('baseline.redirect');
            Route::get('/__baseline/missing', fn () => abort(404))->name('baseline.missing');
            Route::get('/__baseline/sign-in', function () {
                Auth::login(User::query()->firstOrFail());

                return 'signed in';
            })->name('baseline.sign-in');
            Route::get('/__baseline/own-headers', fn () => response('picture bytes', 200, [
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'X-Frame-Options' => 'SAMEORIGIN',
                'Cache-Control' => 'private, no-store',
            ]))->name('baseline.own-headers');
        });
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr10')]
    public function test_nfr2_page_sends_nosniff_referrer_policy_frame_denial_and_csp(): void
    {
        $response = $this->get('/__baseline/page')->assertOk();

        $this->assertHardened($response);
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr10')]
    public function test_nfr2_not_found_responses_send_the_same_headers(): void
    {
        // An unknown URL never reaches the web group; abort(404) inside it does.
        $this->assertHardened($this->get('/__baseline/no-such-page')->assertNotFound());
        $this->assertHardened($this->get('/__baseline/missing')->assertNotFound());
        $this->assertHardened($this->getJson('/__baseline/no-such-page')->assertNotFound());
    }

    #[Group('req-nfr2')]
    public function test_nfr2_redirects_send_the_same_headers(): void
    {
        $this->assertHardened($this->get('/__baseline/redirect')->assertRedirect('/__baseline/page'));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_csp_has_the_required_directives_and_no_unsafe_sources(): void
    {
        $csp = (string) $this->get('/__baseline/page')->headers->get('Content-Security-Policy');
        $directives = [];

        foreach (array_filter(array_map('trim', explode(';', $csp))) as $directive) {
            $parts = preg_split('/\s+/', $directive);
            $directives[array_shift($parts)] = $parts;
        }

        $this->assertSame(["'self'"], $directives['default-src'] ?? null);
        $this->assertSame(["'self'"], $directives['script-src'] ?? null);
        $this->assertSame(["'none'"], $directives['object-src'] ?? null);
        $this->assertSame(["'none'"], $directives['base-uri'] ?? null);
        $this->assertSame(["'none'"], $directives['frame-ancestors'] ?? null);
        $this->assertSame(["'self'"], $directives['form-action'] ?? null);
        $this->assertSame(["'self'", 'data:'], $directives['img-src'] ?? null, 'data: is only for the 2FA QR image.');
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertStringNotContainsString('*', $csp, 'No wildcard sources.');
    }

    #[Group('req-nfr10')]
    public function test_nfr10_responses_to_signed_in_users_are_not_stored(): void
    {
        $guestPage = $this->get('/__baseline/page');
        $this->assertStringNotContainsString('no-store', (string) $guestPage->headers->get('Cache-Control'), 'Control: guests get the default.');

        $this->actingAs(User::factory()->create());

        foreach (['/__baseline/page', '/__baseline/redirect', '/__baseline/missing'] as $uri) {
            $cacheControl = (string) $this->get($uri)->headers->get('Cache-Control');

            $this->assertContains('no-store', array_map('trim', explode(',', $cacheControl)), $uri.': '.$cacheControl);
        }
    }

    /**
     * A real browser, not actingAs(): an unknown URL and /up run outside the web group, so the
     * session is never loaded there. The session cookie alone has to trigger no-store.
     */
    #[Group('req-nfr10')]
    public function test_nfr10_signed_in_browser_gets_no_store_outside_the_web_group_too(): void
    {
        User::factory()->create();
        $this->useFileSessions();
        $cookie = config('session.cookie');

        $this->assertStringNotContainsString('no-store', (string) $this->get('/up')->headers->get('Cache-Control'), 'Control: no cookie, no user.');

        $guestSessionId = $this->get('/__baseline/page')->getCookie($cookie)->getValue();
        $this->startNewBrowserRequest();
        $guestPage = $this->withCookie($cookie, $guestSessionId)->get('/__baseline/page');
        $this->assertStringNotContainsString('no-store', (string) $guestPage->headers->get('Cache-Control'), 'Control: a guest session on a web route.');

        $this->startNewBrowserRequest();
        $sessionId = $this->get('/__baseline/sign-in')->assertOk()->getCookie($cookie)->getValue();
        $this->assertNotSame($guestSessionId, $sessionId, 'Signing in starts a new session.');

        foreach (['/__baseline/page', '/__baseline/no-such-page', '/up'] as $uri) {
            $this->startNewBrowserRequest();
            $cacheControl = (string) $this->withCookie($cookie, $sessionId)->get($uri)->headers->get('Cache-Control');

            $this->assertContains('no-store', array_map('trim', explode(',', $cacheControl)), $uri.': '.$cacheControl);
        }
    }

    #[Group('req-nfr10')]
    public function test_nfr10_headers_a_controller_set_are_kept(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/__baseline/own-headers')->assertOk();

        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    /**
     * Documented exception (design "SecurityHeaders"): with debug mode on, which only the
     * developer overlay uses, the CSP is left out so the Vite dev server and the debug error page
     * work. The NFR-2 headers stay.
     */
    #[Group('req-nfr2')]
    public function test_nfr2_debug_mode_keeps_the_nfr2_headers_and_drops_only_the_csp(): void
    {
        config(['app.debug' => true]);

        $response = $this->get('/__baseline/page')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeaderMissing('Content-Security-Policy');
    }

    #[Group('req-nfr10')]
    public function test_nfr10_policy_constant_matches_the_requirement(): void
    {
        $this->assertSame(self::CSP, SecurityHeaders::CONTENT_SECURITY_POLICY);
    }

    private function assertHardened(TestResponse $response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Content-Security-Policy', self::CSP);
    }
}
