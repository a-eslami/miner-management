<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Self-checks for the TS1 session helpers in Tests\TestCase, and executable answers to the TS8
 * questions about sessions, the password-confirmation clock and the CSRF skip hook.
 */
#[Group('support')]
final class SessionHarnessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function () {
            Route::get('/__session/put', function () {
                session(['probe' => 'stored-value']);

                return 'ok';
            });
            Route::get('/__session/get', fn () => (string) session('probe', 'none'));
            Route::get('/__session/login', function () {
                Auth::login(User::query()->firstOrFail());

                return 'ok';
            });
            Route::get('/__session/whoami', fn () => (string) (Auth::id() ?? 'guest'));
            Route::post('/__session/form', fn () => 'posted');
            Route::middleware(['auth', 'password.confirm'])->get('/__session/confirmed', fn () => 'confirmed');
        });
    }

    /** TS8: in Laravel 13.45 the array driver also sends a session cookie (StartSession::sessionIsPersistent). */
    public function test_ts8_array_session_driver_sends_a_session_cookie(): void
    {
        $this->assertSame('array', config('session.driver'));

        $this->get('/__session/put')->assertOk()->assertCookie(config('session.cookie'));
    }

    public function test_ts1_file_sessions_write_a_session_file_and_send_its_id_as_the_cookie(): void
    {
        $directory = $this->useFileSessions();

        $response = $this->get('/__session/put')->assertOk();
        $sessionId = $response->getCookie(config('session.cookie'))->getValue();

        $this->assertSame('file', config('session.driver'));
        $this->assertFileExists($directory.'/'.$sessionId);
        $this->assertStringContainsString('stored-value', (string) file_get_contents($directory.'/'.$sessionId));
    }

    public function test_ts1_new_browser_request_keeps_only_what_the_session_cookie_restores(): void
    {
        $this->useFileSessions();
        $sessionId = $this->get('/__session/put')->getCookie(config('session.cookie'))->getValue();

        // Negative control: without the reset, the in-memory store leaks into a cookie-less request.
        $this->get('/__session/get')->assertSeeText('stored-value');

        $this->startNewBrowserRequest();
        $this->get('/__session/get')->assertSeeText('none');

        $this->startNewBrowserRequest();
        $this->withCookie(config('session.cookie'), $sessionId)->get('/__session/get')->assertSeeText('stored-value');
    }

    public function test_ts1_new_browser_request_forgets_the_signed_in_user(): void
    {
        $user = User::factory()->create();
        $this->useFileSessions();
        $sessionId = $this->get('/__session/login')->assertOk()->getCookie(config('session.cookie'))->getValue();

        // Negative control: the guard's cached user survives into a cookie-less request.
        $this->get('/__session/whoami')->assertSeeText((string) $user->id);

        $this->startNewBrowserRequest();
        $this->get('/__session/whoami')->assertSeeText('guest');

        $this->startNewBrowserRequest();
        $this->withCookie(config('session.cookie'), $sessionId)->get('/__session/whoami')->assertSeeText((string) $user->id);
    }

    /**
     * TS1, task 11a: freshBrowser() also forgets the ResponseFactory singleton. RequirePassword
     * (password.confirm) redirects through it and saves the intended URL with the Redirector the
     * factory was built with, so without the reset the second browser's intended URL would go to
     * the first browser's session store (negative control below).
     */
    public function test_ts1_fresh_browser_saves_the_intended_url_in_the_new_browsers_session(): void
    {
        [$first, $secondId] = $this->twoBrowsersOpenAPageThatNeedsAConfirmedPassword(fn () => $this->freshBrowser());

        $this->assertSame(url('/__session/confirmed?browser=b'), $this->storedSessionValue($secondId, 'url.intended'));
        $this->assertSame(url('/__session/confirmed?browser=a'), $first->get('url.intended'), 'The first browser keeps its own.');
    }

    /** @return array<string, array{0: string}> */
    public static function narrowerResets(): array
    {
        return [
            'startNewBrowserRequest() alone' => ['session and guards'],
            'the task 5 freshBrowser(), which kept the ResponseFactory' => ['all but the response factory'],
        ];
    }

    /**
     * Negative control for the test above: with a narrower reset between the browsers, the second
     * browser's session has no intended URL, because it was put in the first browser's store.
     */
    #[DataProvider('narrowerResets')]
    public function test_ts1_control_a_narrower_reset_saves_the_intended_url_in_the_previous_browsers_store(string $reset): void
    {
        [$first, $secondId] = $this->twoBrowsersOpenAPageThatNeedsAConfirmedPassword(function () use ($reset): void {
            $this->startNewBrowserRequest();

            if ($reset === 'all but the response factory') {
                $this->app->forgetInstance('redirect');
                Redirect::clearResolvedInstance();

                foreach (Route::getRoutes()->getRoutes() as $route) {
                    $route->flushController();
                }
            }
        });

        $this->assertNull($this->storedSessionValue($secondId, 'url.intended'), 'The second browser lost its intended URL.');
        $this->assertSame(url('/__session/confirmed?browser=b'), $first->get('url.intended'), "It went to the first browser's store.");
    }

    /**
     * TS8: RequirePassword reads Date::now(), so travel() expires a confirmation. A timestamp taken
     * with time() would not follow a frozen or travelled clock; use now()->unix().
     */
    public function test_ts8_password_confirmation_expiry_follows_carbon_time(): void
    {
        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');
        $user = User::factory()->create();
        $timeout = (int) config('auth.password_timeout');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->get('/__session/confirmed')->assertOk();

        $this->travel($timeout)->seconds();
        $this->get('/__session/confirmed')->assertOk();

        $this->travel(1)->seconds();
        $this->get('/__session/confirmed')->assertRedirect(route('password.confirm'));
    }

    /**
     * TS8: PreventRequestForgery::runningUnitTests() skips CSRF while the environment is "testing".
     * withRealCsrfProtection() leaves "testing", which re-enables it for every subclass in the web
     * group, whatever class tasks 4-11 put there, and keeps logs capturable.
     */
    public function test_ts8_csrf_is_enforced_once_the_environment_is_not_testing(): void
    {
        $this->withRealCsrfProtection();
        $logs = LogCapture::start(['default']);

        $this->post('/__session/form')->assertStatus(419);

        $this->withSession(['_token' => 'minertest-csrf-token'])
            ->post('/__session/form', ['_token' => 'minertest-csrf-token'])
            ->assertOk()
            ->assertSeeText('posted');

        Log::info('logged after leaving testing');
        $this->assertCount(1, $logs->recordsWithMessage('default', 'logged after leaving testing'), 'Logs still reach LogCapture.');
    }

    /**
     * Two browsers, one after the other, sign in and open a password.confirm page without having
     * confirmed the password; each is sent to the confirmation page. The first starts from a full
     * reset; $resetBetween runs before the second.
     *
     * @return array{0: Store, 1: string} the first browser's session store, still in memory, and
     *                                    the second browser's session ID
     */
    private function twoBrowsersOpenAPageThatNeedsAConfirmedPassword(Closure $resetBetween): array
    {
        $user = User::factory()->create();
        $this->useFileSessions();
        $cookie = config('session.cookie');

        $this->freshBrowser();
        $firstId = $this->actingAs($user)->get('/__session/confirmed?browser=a')
            ->assertRedirect(route('password.confirm'))
            ->getCookie($cookie)->getValue();
        $first = $this->app['session.store'];

        $this->assertSame($firstId, $first->getId());
        $this->assertSame(url('/__session/confirmed?browser=a'), $this->storedSessionValue($firstId, 'url.intended'), 'Control: the first browser has its intended URL.');

        $resetBetween();

        $secondId = $this->actingAs($user)->get('/__session/confirmed?browser=b')
            ->assertRedirect(route('password.confirm'))
            ->getCookie($cookie)->getValue();
        $this->assertNotSame($firstId, $secondId, 'The second browser has a session of its own.');

        return [$first, $secondId];
    }

    /** A value of the session as saved in its file: what the browser's next request starts from. */
    private function storedSessionValue(string $sessionId, string $key): mixed
    {
        $this->startNewBrowserRequest();
        $session = $this->app['session']->driver();
        $session->setId($sessionId);
        $session->start();
        $value = $session->get($key);
        $this->startNewBrowserRequest();

        return $value;
    }
}
