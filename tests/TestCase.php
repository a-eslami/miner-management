<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\CachedState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Response;
use RuntimeException;
use Tests\Support\ImageFixtures;

/**
 * Base class for every test that boots the application (design.md TS0, TS1, "Test isolation").
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Mirrors Illuminate\Foundation\Testing\TestCase::createApplication() (Laravel 13.45) with two
     * additions: a hermetic environment file, and the isolation guard before any test trait runs.
     */
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        // The project has no .env by design (NFR-3); the test environment comes only from
        // phpunit.xml (forced), the container and tests/bootstrap.php. Pointing Dotenv at an empty,
        // always-present source keeps it from probing base_path('.env'): phpdotenv's suppressed
        // file_get_contents() warning is otherwise shown as a WARN by Collision's printer in
        // `php artisan test`. It also keeps a developer's local .env out of the suite.
        $app->useEnvironmentPath('/dev')->loadEnvironmentFrom('null');

        $this->traitsUsedByTest = class_uses_recursive(static::class);

        if (isset(CachedState::$cachedConfig, $this->traitsUsedByTest[WithCachedConfig::class])) {
            $this->markConfigCached($app);
        }

        if (isset(CachedState::$cachedRoutes, $this->traitsUsedByTest[WithCachedRoutes::class])) {
            $app->booting(fn () => $this->markRoutesCached($app));
        }

        $app->make(Kernel::class)->bootstrap();

        // Runs before setUpTraits(), so RefreshDatabase never migrates a database that is not the
        // in-memory one (Illuminate\Foundation\Testing\Concerns\InteractsWithTestCaseLifecycle).
        static::assertIsolatedTestEnvironment($app);

        return $app;
    }

    /**
     * Fail fast unless the application is in the isolated test configuration.
     *
     * @throws RuntimeException when any isolation setting did not take effect
     */
    public static function assertIsolatedTestEnvironment(Application $app): void
    {
        $config = $app['config'];
        $problems = [];

        if (! $app->environment('testing')) {
            $problems[] = sprintf('the environment is "%s", not "testing"', $app->environment());
        }

        if ($app->configurationIsCached()) {
            $problems[] = 'a cached configuration is in use, so phpunit.xml values are ignored';
        }

        $default = $config->get('database.default');
        $connection = (array) $config->get('database.connections.'.$default, []);

        if ($default !== 'sqlite' || ($connection['driver'] ?? null) !== 'sqlite') {
            $problems[] = sprintf('the default database connection is "%s", not sqlite', (string) $default);
        }

        if (($connection['database'] ?? null) !== ':memory:') {
            $problems[] = 'the database is not :memory:';
        }

        if (! empty($connection['url'])) {
            $problems[] = 'DB_URL is set';
        }

        if ($config->get('cache.default') !== 'array') {
            $problems[] = sprintf('the cache store is "%s", not "array"', (string) $config->get('cache.default'));
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'Refusing to run tests outside the isolated test environment: '.implode('; ', $problems)
                .'. Check the force="true" values in phpunit.xml and that bootstrap/cache/config.php does not exist.'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app === null) {
            return; // A #[UnitTest] method: the framework was not booted.
        }

        $this->withoutVite();

        Http::preventStrayRequests();

        // preventStrayProcesses() only applies while the factory is recording, which fake() turns
        // on (Illuminate\Process\PendingProcess::run). fake([]) registers no handlers, so every
        // process that a test does not fake explicitly throws.
        Process::preventStrayProcesses();
        Process::fake([]);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            ImageFixtures::cleanup();
        }
    }

    /**
     * Use the runtime session driver (file, ADR-15) in a per-test temporary directory, so responses
     * carry a real session cookie and session state lives only in files (TS1).
     *
     * @return string the session directory
     */
    protected function useFileSessions(): string
    {
        $directory = sys_get_temp_dir().'/minertest-sessions-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);

        config(['session.driver' => 'file', 'session.files' => $directory]);
        $this->startNewBrowserRequest();

        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($directory));

        return $directory;
    }

    /**
     * Turn CSRF verification back on for this test (TS1, TS6 NFR-1a).
     *
     * PreventRequestForgery, and any subclass in the web group, skips verification while the
     * environment is "testing" (runningUnitTests()). Leaving "testing" has one other effect that
     * matters here: with LOG_CHANNEL=null the default log channel is null, and LogManager only maps
     * that to the "null" channel while running unit tests; otherwise it falls back to the emergency
     * logger (storage/logs/laravel.log) and LogCapture would see nothing. So name the channel.
     */
    protected function withRealCsrfProtection(): static
    {
        $this->app['env'] = 'local';
        config(['logging.default' => 'null']);

        return $this;
    }

    /**
     * Forget the session store and auth guards the previous request left in memory, so the next
     * request is only as authenticated as the cookies it sends (TS1).
     *
     * This is the narrow reset: objects built during an earlier request that hold on to its session
     * store or guard survive it (see freshBrowser()). Use it to read a stored session or for
     * requests that neither redirect with flashed data nor go through Fortify's controllers or
     * password.confirm; otherwise use freshBrowser().
     */
    protected function startNewBrowserRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    /**
     * Make the next request come from a new browser, as a new PHP process would see it: only the
     * cookies the test sends carry state (TS1).
     *
     * startNewBrowserRequest(), plus three objects that outlive a request inside one test process
     * and keep the previous browser's session store or guard:
     *   - the "redirect" singleton (Redirector) holds the session store it was built with, so a
     *     redirect's flashed errors would go to the old store;
     *   - the ResponseFactory singleton holds the Redirector it was built with, so
     *     RequirePassword (password.confirm) would save the intended URL in the old session;
     *   - each Route caches its controller instance, and Fortify's controllers hold the
     *     StatefulGuard they were built with, so the 2FA challenge would sign in on the old guard.
     * Facade caches of the first two are cleared too.
     */
    protected function freshBrowser(): void
    {
        $this->startNewBrowserRequest();

        $this->app->forgetInstance('redirect');
        Redirect::clearResolvedInstance();

        $this->app->forgetInstance(ResponseFactory::class);
        Response::clearResolvedInstance();

        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * The validation messages flashed by the last request, by field, read the way
     * TestResponse::assertSessionHasErrors() reads them: the store is restarted, so the JSON
     * session serialisation turns them back into an error bag. Call it once per request: a second
     * restart in the same process empties the bag (Store::marshalErrorBag expects an array).
     *
     * @return array<string, list<string>>
     */
    protected function flashedErrors(): array
    {
        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        return $session->get('errors')?->getBag('default')->getMessages() ?? [];
    }
}
