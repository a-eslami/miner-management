<?php

namespace Tests\Feature\ProfileSmoke;

use App\Actions\StoreProfilePicture;
use App\Http\Middleware\RequireCsrfToken;
use App\Http\Middleware\StartSession;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 10a: the navigation's profile picture never becomes the session's previous URL (7.1,
 * NFR-6), so a form that fails validation goes back to the form and shows its errors, even when
 * the browser sends no Referer header.
 *
 * The flow tests run like a browser: file sessions, and before every request the in-memory
 * session, guards and redirector are forgotten (TS1, Tests\TestCase::freshBrowser()), so state
 * between requests lives only in the session file named by the cookie. The signed-in user is set
 * again for each request with actingAs().
 */
final class PreviousUrlTest extends TestCase
{
    use RefreshDatabase;

    /** No name and a worker name with a space; the other two fields are valid. */
    private const INVALID_MINER = [
        'name' => '',
        'ip_address' => '192.0.2.10',
        'pool_url' => 'stratum+tcp://pool-1.example.com:3333',
        'worker_name' => 'rig 1',
    ];

    private User $user;

    /** The session ID the browser holds, from the last response's session cookie. */
    private ?string $sessionId = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(StoreProfilePicture::DISK);

        // Stored through the Action rather than an upload request, so no request in these tests
        // has ever been given a Referer (from() keeps one for every later request).
        $this->user = User::factory()->create();
        $this->app->make(StoreProfilePicture::class)
            ->handle($this->user, ImageFixtures::upload(ImageFixtures::png(64, 32), 'me.png', 'image/png'));
        $this->user->refresh();
        $this->assertNotNull($this->user->profile_picture_path, 'The user has a profile picture.');
    }

    /**
     * The form page, then its navigation picture, then the form posted without a Referer: the
     * redirect goes to the form, which shows the errors linked to their fields.
     */
    #[Group('req-7.1')]
    #[Group('req-nfr6')]
    public function test_7_1_nfr6_a_form_posted_without_a_referer_goes_back_to_the_form_not_the_picture(): void
    {
        $this->useFileSessions();
        $pictureUrl = $this->openFormAndLoadPicture();

        $this->assertSame(route('miners.create'), $this->storedSession()->previousUrl(), 'The picture GET left the previous URL alone.');
        $this->assertSame('miners.create', $this->storedSession()->previousRoute());

        $this->asBrowser(fn () => $this->post(route('miners.store'), self::INVALID_MINER))
            ->assertRedirect(route('miners.create'));
        $this->assertFalse($this->app['request']->headers->has('referer'), 'The POST carried no Referer.');
        $this->assertNotSame($pictureUrl, $this->storedSession()->previousUrl());

        $form = $this->document($this->asBrowser(fn () => $this->get(route('miners.create')))->assertOk());

        foreach (['name', 'worker_name'] as $field) {
            $input = $form->querySelector('input#'.$field);

            $this->assertSame('true', $input?->getAttribute('aria-invalid'), $field);
            $this->assertSame($field.'-error', $input?->getAttribute('aria-describedby'), $field);
            $this->assertNotSame('', trim((string) $form->querySelector('#'.$field.'-error')?->textContent), $field);
            $this->assertNotNull($form->querySelector('#error-summary a[href="#'.$field.'"]'), $field);
        }

        $this->assertNull($form->querySelector('input#ip_address')?->getAttribute('aria-invalid'), 'A valid field is not marked.');
        $this->assertSame('192.0.2.10', $form->querySelector('input#ip_address')?->getAttribute('value'), 'Old input is kept.');
        $this->assertStringStartsWith('Error: ', (string) $form->querySelector('title')?->textContent);
    }

    /**
     * Control: the same flow with the framework's StartSession, which this task replaced. The picture
     * becomes the previous URL and the refused form is sent to the picture, so the test above can
     * fail.
     */
    #[Group('req-7.1')]
    #[Group('req-nfr6')]
    public function test_7_1_nfr6_control_with_the_framework_session_middleware_the_form_goes_back_to_the_picture(): void
    {
        $this->app->bind(StartSession::class, static fn ($app) => $app->make(FrameworkStartSession::class));
        $this->assertNotInstanceOf(StartSession::class, $this->app->make(StartSession::class));

        $this->useFileSessions();
        $pictureUrl = $this->openFormAndLoadPicture();

        $this->assertSame($pictureUrl, $this->storedSession()->previousUrl(), 'Without the fix the picture is the previous URL.');

        $this->asBrowser(fn () => $this->post(route('miners.store'), self::INVALID_MINER))
            ->assertRedirect($pictureUrl);
    }

    /**
     * The subclass takes the framework StartSession's place in every web route: after the cookie
     * middleware, before the errors, CSRF, auth, throttle and bindings. The framework class runs
     * nowhere.
     */
    #[Group('req-7.1')]
    #[Group('req-nfr6')]
    public function test_7_1_nfr6_the_session_middleware_keeps_its_place_in_every_web_route(): void
    {
        $webRoutes = RouteInventory::withMiddleware('web');
        $this->assertNotEmpty($webRoutes);

        foreach ($webRoutes as $route) {
            $resolved = RouteInventory::resolvedMiddleware($route);

            $this->assertSame(
                [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class],
                array_slice($resolved, 0, 4),
                RouteInventory::describe($route),
            );
            $this->assertNotContains(FrameworkStartSession::class, $resolved, RouteInventory::describe($route));
        }

        // The form route of the flow above: the session starts before CSRF, auth and the bindings.
        $store = RouteInventory::routes()->first(fn ($route) => $route->getName() === 'miners.store');
        $resolved = array_map(static fn (string $m): string => explode(':', $m, 2)[0], RouteInventory::resolvedMiddleware($store));
        $positions = array_map(
            static fn (string $class): int|false => array_search($class, $resolved, true),
            [StartSession::class, ShareErrorsFromSession::class, RequireCsrfToken::class, Authenticate::class, SubstituteBindings::class],
        );

        foreach ($positions as $position) {
            $this->assertIsInt($position, implode(', ', $resolved));
        }

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, implode(', ', $resolved));
    }

    /**
     * The priority list names only the framework class, and still sorts the subclass: a route that
     * declares auth before the web group runs the session middleware before auth.
     */
    #[Group('req-7.1')]
    public function test_7_1_the_priority_list_sorts_the_subclass_like_the_framework_class(): void
    {
        $route = Route::middleware(['auth', 'web'])->get('/__previous-url/priority', fn () => 'ok');

        $this->assertSame(
            [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, Authenticate::class],
            array_slice(RouteInventory::resolvedMiddleware($route), 0, 5),
        );
        $this->assertContains(FrameworkStartSession::class, $this->app['router']->middlewarePriority);
        $this->assertNotContains(StartSession::class, $this->app['router']->middlewarePriority, 'No entry of its own is needed.');
    }

    /**
     * The framework binds its StartSession with a cache resolver for session blocking; the container
     * builds the subclass itself, so its constructor supplies the resolver. A blocking route works.
     */
    #[Group('req-7.1')]
    public function test_7_1_session_blocking_still_works_with_the_subclass(): void
    {
        Route::middleware('web')->get('/__previous-url/blocking', fn () => 'blocking-ok')->block(5, 5);

        $this->get('/__previous-url/blocking')->assertOk()->assertSeeText('blocking-ok');
    }

    /**
     * Open the add-miner form, then load the picture its navigation shows, as the browser does.
     *
     * @return string the picture URL
     */
    private function openFormAndLoadPicture(): string
    {
        $page = $this->asBrowser(fn () => $this->get(route('miners.create')))->assertOk();
        $pictureUrl = (string) $this->document($page)->querySelector('img[data-avatar="picture"]')?->getAttribute('src');

        $this->assertSame(route('profile-pictures.show', $this->user), $pictureUrl, 'The form page shows the picture.');
        $this->assertSame(route('miners.create'), $this->storedSession()->previousUrl());

        $this->asBrowser(fn () => $this->get($pictureUrl))->assertOk()->assertHeader('Content-Type', 'image/webp');

        return $pictureUrl;
    }

    /**
     * One request from the same browser: only the session cookie carries state from earlier
     * requests (TS1, Tests\TestCase::freshBrowser()). Keeps the session ID from the
     * response's cookie.
     *
     * @param  callable(): TestResponse  $request
     */
    private function asBrowser(callable $request): TestResponse
    {
        // Also forgets the "redirect" singleton, which would otherwise flash the refused form's
        // errors into the store of an earlier request.
        $this->freshBrowser();
        $this->actingAs($this->user);

        if ($this->sessionId !== null) {
            $this->withCookie(config('session.cookie'), $this->sessionId);
        }

        $response = $request();
        $this->sessionId = $response->getCookie(config('session.cookie'))?->getValue() ?? $this->sessionId;

        return $response;
    }

    /** The session as saved in its file: what the browser's next request starts from. */
    private function storedSession(): Store
    {
        $this->assertNotNull($this->sessionId, 'The browser has a session cookie.');

        $this->startNewBrowserRequest();
        $session = $this->app['session']->driver();
        $session->setId($this->sessionId);
        $session->start();
        $this->startNewBrowserRequest();

        return $session;
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
