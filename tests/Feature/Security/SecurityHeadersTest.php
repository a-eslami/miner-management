<?php

namespace Tests\Feature\Security;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Auth\ProtectedPages;
use Tests\Support\RouteInventory;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * NFR-2 and NFR-10 over every real HTML page and the error responses (task 11c; design TS6
 * NFR-2, traceability rows NFR-2a-c and NFR-10).
 *
 * Every GET page in the web group (RouteInventory::htmlPages(), pinned against ProtectedPages) is
 * requested by a guest and by a signed-in user, with real IDs; the 2FA settings page in its three
 * states. Error responses: 404 (another user's miner, an unknown URL), 419 (real CSRF), 429 (the
 * pool change limit) and 500 (a route that exists only in this test and throws).
 *
 * Limit: the base TestCase calls withoutVite(), so the built CSS <link> tags are not rendered in
 * these responses; the cross-origin scan covers everything else on the pages.
 */
final class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const PASSWORD = 'violet-anchor-47-maple';

    /** NFR-10's required directives, each with exactly these sources. */
    private const REQUIRED_CSP = [
        'default-src' => ["'self'"],
        'script-src' => ["'self'"],
        'object-src' => ["'none'"],
        'base-uri' => ["'none'"],
        'frame-ancestors' => ["'none'"],
        'form-action' => ["'self'"],
    ];

    /** Attributes whose value is a URL the browser may load or navigate to. */
    private const URL_ATTRIBUTES = ['src', 'href', 'action', 'formaction', 'poster', 'data', 'background', 'cite', 'manifest', 'ping', 'xlink:href'];

    private int $users = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr2a')]
    #[Group('req-nfr2b')]
    #[Group('req-nfr2c')]
    public function test_nfr2_every_html_page_sends_nosniff_referrer_policy_and_frame_denial(): void
    {
        $responses = $this->pageResponses();

        $this->assertSame([], $this->nfr2Problems($responses));
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr2a')]
    #[Group('req-nfr2b')]
    #[Group('req-nfr2c')]
    public function test_nfr2_error_responses_404_429_500_send_the_same_headers(): void
    {
        $responses = $this->errorResponses();

        $this->assertSame([], $this->nfr2Problems($responses));
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr2a')]
    #[Group('req-nfr2b')]
    #[Group('req-nfr2c')]
    #[Group('req-nfr10')]
    public function test_nfr2_csrf_419_response_sends_the_same_headers_and_csp(): void
    {
        $this->withRealCsrfProtection();
        $user = $this->user();

        $responses = [
            '419 signed in' => [$this->actingAs($user)->post(route('miners.store'), ['name' => 'Rig 1'])->assertStatus(419), true],
        ];
        $this->freshBrowser();
        $responses['419 guest'] = [$this->post(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD])->assertStatus(419), false];

        $this->assertSame([], $this->nfr2Problems($responses));
        $this->assertSame([], $this->cspProblems($responses));
        $this->assertSame([], $this->cacheProblems($responses));
        $this->assertSame([], $this->crossOriginProblems($responses));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_every_html_response_sends_the_strict_csp(): void
    {
        $responses = $this->pageResponses() + $this->errorResponses();

        $this->assertSame([], $this->cspProblems($responses));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_csp_without_unsafe_inline_and_no_store_for_signed_in(): void
    {
        $responses = $this->pageResponses() + $this->errorResponses();
        $signedIn = array_filter($responses, static fn (array $entry): bool => $entry[1]);

        $this->assertGreaterThanOrEqual(12, count($signedIn), 'Control: signed-in pages and errors were requested.');
        $this->assertSame([], $this->cspProblems($responses));
        $this->assertSame([], $this->cacheProblems($responses));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_pages_load_no_cross_origin_resources(): void
    {
        // The scanner itself: it must flag each of these, and pass the same-origin forms.
        $crafted = '<!DOCTYPE html><html><head><link rel="stylesheet" href="https://cdn.example.net/a.css">'
            .'<script src="//cdn.example.net/a.js"></script><base href="https://example.net/"></head><body>'
            .'<img src="http://localhost:8080/x.png"><img srcset="/a.png 1x, https://img.example.net/b.png 2x">'
            .'<a href="javascript:alert(1)">x</a><form action="https://evil.example.net/"></form>'
            .'<iframe src="data:text/html,x"></iframe><p style="background:url(https://example.net/bg.png)">x</p>'
            .'<meta http-equiv="refresh" content="0;url=https://evil.example.net/">'
            .'<a href="/miners">ok</a><a href="#main">ok</a><img src="data:image/png;base64,AAAA" alt="">'
            .'<a href="http://localhost/login">ok</a></body></html>';
        [$problems, $references] = $this->foreignReferences($crafted);
        $this->assertCount(11, $problems, implode("\n", $problems));
        $this->assertSame(15, $references);

        $responses = $this->pageResponses() + $this->errorResponses();

        $this->assertSame([], $this->crossOriginProblems($responses));
    }

    /**
     * Every HTML page, as a guest and as a signed-in user, with the status each should have. The
     * pinned page sets come from ProtectedPages (task 11b).
     *
     * @return array<string, array{0: TestResponse, 1: bool}> label => [response, signed in]
     */
    private function pageResponses(): array
    {
        $pages = RouteInventory::htmlPages()->sortBy(static fn (RoutingRoute $route): string => (string) $route->getName())->values();
        $this->assertSame(
            collect(ProtectedPages::GUEST_PAGES)->merge(ProtectedPages::PAGES)->sort()->values()->all(),
            ProtectedPages::names($pages),
            'Every HTML page is either a pinned guest page or a pinned signed-in page.',
        );

        $user = $this->user();
        $miner = Miner::factory()->for($user)->create(['name' => 'Rig Headers-01']);
        PoolChangeLog::factory()->forMiner($miner)->count(2)->create();
        $user->forceFill(['profile_picture_path' => str_repeat('a', 40).'.webp'])->save();
        $user = $user->fresh();
        $pending = $this->enableTwoFactorFor($this->user(), confirmed: false);
        $enabled = $this->enableTwoFactorFor($this->user());
        $ids = ['miner' => $miner->id, 'user' => $user->id];

        $responses = [];

        foreach ($pages as $route) {
            $name = (string) $route->getName();
            $url = ProtectedPages::url($route, $ids);
            $protected = in_array($name, ProtectedPages::PAGES, true);

            // Guest. The 2FA challenge page renders only for a pending sign-in.
            $this->freshBrowser();
            if ($name === 'two-factor.login') {
                $this->withPendingTwoFactorLogin($enabled);
            }
            $response = $this->get($url);
            $this->assertSame($protected || $name === 'home' ? 302 : 200, $response->getStatusCode(), "guest {$url}");
            $responses["guest {$name}"] = [$response, false];

            // Signed in, with a recent password confirmation so the 2FA settings page opens.
            $this->freshBrowser();
            $response = $this->actingWithRecentPassword($user)->get($url);
            $this->assertSame($protected ? 200 : 302, $response->getStatusCode(), "signed in {$url}");
            $responses["signed in {$name}"] = [$response, true];
        }

        foreach (['pending' => $pending, 'on' => $enabled] as $state => $owner) {
            $this->freshBrowser();
            $response = $this->actingWithRecentPassword($owner)->get(route('settings.two-factor'))->assertOk();
            $this->assertStringContainsString('data-two-factor-state="'.$state.'"', (string) $response->getContent());
            $responses["signed in settings.two-factor ({$state})"] = [$response, true];
        }

        return $responses;
    }

    /**
     * 404, 429 and 500, each rendered by the app's error handling.
     *
     * @return array<string, array{0: TestResponse, 1: bool}>
     */
    private function errorResponses(): array
    {
        Route::middleware('web')->get('/__security/explode', static fn () => throw new RuntimeException('minertest-headers-500'))
            ->name('security.explode');

        $user = $this->user();
        $other = Miner::factory()->for($this->user())->create();
        $own = Miner::factory()->for($user)->create(['pool_url' => 'stratum+tcp://pool-1.example.com:3333']);
        $responses = [];

        $this->freshBrowser();
        $responses['404 another user\'s miner'] = [$this->actingAs($user)->get(route('miners.show', $other))->assertNotFound(), true];

        $this->freshBrowser();
        $responses['404 unknown URL'] = [$this->get('/__security/no-such-page')->assertNotFound(), false];

        $this->freezeTime();
        for ($i = 2; $i <= 6; $i++) {
            $this->freshBrowser();
            $this->actingAs($user)->patch(route('miners.pool-url.update', $own), ['pool_url' => "stratum+tcp://pool-{$i}.example.com:3333"])
                ->assertRedirect();
        }
        $this->freshBrowser();
        $responses['429 pool change limit'] = [
            $this->actingAs($user)->patch(route('miners.pool-url.update', $own), ['pool_url' => 'stratum+tcp://pool-7.example.com:3333'])->assertStatus(429),
            true,
        ];

        $this->freshBrowser();
        $responses['500 signed in'] = [$this->actingAs($user)->get('/__security/explode')->assertStatus(500), true];

        $this->freshBrowser();
        $responses['500 guest'] = [$this->get('/__security/explode')->assertStatus(500), false];

        return $responses;
    }

    /**
     * NFR-2: nosniff, the referrer policy, and framing denied both ways.
     *
     * @param  array<string, array{0: TestResponse, 1: bool}>  $responses
     * @return list<string>
     */
    private function nfr2Problems(array $responses): array
    {
        $problems = [];

        foreach ($responses as $label => [$response]) {
            $expected = [
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'strict-origin-when-cross-origin',
                'X-Frame-Options' => 'DENY',
            ];

            foreach ($expected as $header => $value) {
                if ($response->headers->get($header) !== $value) {
                    $problems[] = "{$label}: {$header} is ".var_export($response->headers->get($header), true);
                }
            }

            if (($this->cspDirectives($response)['frame-ancestors'] ?? null) !== ["'none'"]) {
                $problems[] = "{$label}: CSP frame-ancestors is not 'none'";
            }

            if (! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                $problems[] = "{$label}: not an HTML response (".$response->headers->get('Content-Type').')';
            }
        }

        $this->assertNotEmpty($responses);

        return $problems;
    }

    /**
     * NFR-10: the required directives with exactly the required sources, and nothing unsafe.
     *
     * @param  array<string, array{0: TestResponse, 1: bool}>  $responses
     * @return list<string>
     */
    private function cspProblems(array $responses): array
    {
        $problems = [];

        foreach ($responses as $label => [$response]) {
            $csp = (string) $response->headers->get('Content-Security-Policy');
            $directives = $this->cspDirectives($response);

            foreach (self::REQUIRED_CSP as $directive => $sources) {
                if (($directives[$directive] ?? null) !== $sources) {
                    $problems[] = "{$label}: {$directive} is ".var_export($directives[$directive] ?? null, true);
                }
            }

            foreach (["'unsafe-inline'", "'unsafe-eval'", "'unsafe-hashes'", "'strict-dynamic'", '*', 'http:', 'https:'] as $unsafe) {
                foreach (['script-src', 'default-src'] as $directive) {
                    if (in_array($unsafe, $directives[$directive] ?? [], true)) {
                        $problems[] = "{$label}: {$directive} allows {$unsafe}";
                    }
                }
            }

            if (str_contains($csp, 'unsafe-inline') || str_contains($csp, 'unsafe-eval')) {
                $problems[] = "{$label}: the CSP contains an unsafe source: {$csp}";
            }
        }

        $this->assertNotEmpty($responses);

        return $problems;
    }

    /**
     * NFR-10: every response to a signed-in user says no-store.
     *
     * @param  array<string, array{0: TestResponse, 1: bool}>  $responses
     * @return list<string>
     */
    private function cacheProblems(array $responses): array
    {
        $problems = [];

        foreach ($responses as $label => [$response, $signedIn]) {
            $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));

            if ($signedIn && ! in_array('no-store', $directives, true)) {
                $problems[] = "{$label}: Cache-Control is ".$response->headers->get('Cache-Control');
            }
        }

        return $problems;
    }

    /**
     * NFR-10: nothing in the markup points at another origin.
     *
     * @param  array<string, array{0: TestResponse, 1: bool}>  $responses
     * @return list<string>
     */
    private function crossOriginProblems(array $responses): array
    {
        $problems = [];

        foreach ($responses as $label => [$response]) {
            [$found, $references] = $this->foreignReferences((string) $response->getContent());

            if ($references === 0) {
                $problems[] = "{$label}: no URL found in the markup; the scan would pass vacuously";
            }

            foreach ($found as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        return $problems;
    }

    /** @return array<string, list<string>> directive => sources */
    private function cspDirectives(TestResponse $response): array
    {
        $directives = [];

        foreach (array_filter(array_map('trim', explode(';', (string) $response->headers->get('Content-Security-Policy')))) as $directive) {
            $parts = preg_split('/\s+/', $directive) ?: [];
            $directives[strtolower((string) array_shift($parts))] = $parts;
        }

        return $directives;
    }

    /**
     * Every URL in the document that the browser could load or go to, checked against the app's
     * origin: URL attributes, srcset, meta refresh, url() and @import in style attributes and
     * <style> elements, and any <base> element. data: is allowed only as an <img> source (the
     * 2FA QR code).
     *
     * @return array{0: list<string>, 1: int} the problems, and how many URLs were checked
     */
    private function foreignReferences(string $html): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $problems = [];
        $references = 0;

        foreach ($document->getElementsByTagName('*') as $element) {
            /** @var Element $element */
            $tag = strtolower($element->localName);

            if ($tag === 'base') {
                $problems[] = '<base> element present';
            }

            $urls = [];

            foreach (self::URL_ATTRIBUTES as $attribute) {
                if ($element->hasAttribute($attribute)) {
                    $urls[] = [$attribute, (string) $element->getAttribute($attribute)];
                }
            }

            if ($element->hasAttribute('srcset')) {
                foreach (explode(',', (string) $element->getAttribute('srcset')) as $candidate) {
                    $urls[] = ['srcset', (string) strtok(trim($candidate), " \t\n")];
                }
            }

            if ($tag === 'meta' && strtolower((string) $element->getAttribute('http-equiv')) === 'refresh'
                && preg_match('/url\s*=\s*[\'"]?([^\'"]+)/i', (string) $element->getAttribute('content'), $match) === 1) {
                $urls[] = ['refresh', $match[1]];
            }

            $css = ($element->hasAttribute('style') ? (string) $element->getAttribute('style') : '')
                .($tag === 'style' ? (string) $element->textContent : '');
            preg_match_all('/(?:url\(\s*[\'"]?|@import\s+[\'"])([^\'")\s]+)/i', $css, $matches);
            foreach ($matches[1] as $url) {
                $urls[] = ['css', $url];
            }

            foreach ($urls as [$attribute, $url]) {
                $references++;

                if (! $this->isSameOrigin($url, $tag === 'img' && in_array($attribute, ['src', 'srcset'], true))) {
                    $problems[] = "<{$tag} {$attribute}=\"{$url}\">";
                }
            }
        }

        return [$problems, $references];
    }

    private function isSameOrigin(string $url, bool $dataAllowed): bool
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return true;
        }

        if (preg_match('/\A([a-z][a-z0-9+.-]*):/i', $url, $scheme) === 1) {
            $scheme = strtolower($scheme[1]);

            if ($scheme === 'data') {
                return $dataAllowed;
            }

            if (! in_array($scheme, ['http', 'https'], true)) {
                return false;
            }
        } elseif (! str_starts_with($url, '//')) {
            return true; // A relative URL.
        }

        $target = parse_url(str_starts_with($url, '//') ? 'http:'.$url : $url);
        $app = parse_url((string) config('app.url'));

        if (! is_array($target) || ! is_array($app)) {
            return false;
        }

        $origin = static fn (array $parts): string => strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').':'
            .($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80)));

        return $origin($target) === $origin($app);
    }

    private function user(): User
    {
        $n = ++$this->users;

        return User::factory()->create(['email' => "headers-{$n}@example.com", 'password' => self::PASSWORD])->fresh();
    }
}
