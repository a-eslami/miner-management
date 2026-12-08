<?php

namespace Tests\Feature\Meta;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionObject;
use RuntimeException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * 8.5: the suite runs on a clean checkout with one command. It needs no .env, no built assets and
 * no network, and it can only ever touch its own in-memory database (design.md "Test isolation").
 */
#[Group('req-8.5')]
final class TestEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    /** The values phpunit.xml must force over the container environment. */
    private const FORCED = [
        'APP_ENV' => 'testing',
        'BROADCAST_CONNECTION' => 'null',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
        'HASH_DRIVER' => 'argon2id',
        'ARGON_MEMORY' => '1024',
        'ARGON_TIME' => '1',
        'ARGON_THREADS' => '1',
        'LOG_CHANNEL' => 'null',
        'LOG_SECURITY_STREAM' => 'php://memory',
        'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
    ];

    public function test_8_5_phpunit_xml_forces_every_isolation_value(): void
    {
        $xml = simplexml_load_file(base_path('phpunit.xml'));
        $env = [];
        $server = [];

        foreach ($xml->php->env as $node) {
            $env[(string) $node['name']] = ['value' => (string) $node['value'], 'force' => (string) $node['force']];
        }

        foreach ($xml->php->server as $node) {
            $server[(string) $node['name']] = (string) $node['value'];
        }

        foreach (self::FORCED as $name => $value) {
            $this->assertArrayHasKey($name, $env, "phpunit.xml sets {$name}");
            $this->assertSame(['value' => $value, 'force' => 'true'], $env[$name], "{$name} is forced for getenv() and \$_ENV");
        }

        // Laravel's Env reads $_SERVER first; force="true" does not write it (PHPUnit PhpHandler).
        $expected = self::FORCED;
        ksort($expected);
        ksort($server);
        $this->assertSame($expected, $server, 'The <server> list matches the forced <env> list.');

        $this->assertArrayNotHasKey('BCRYPT_ROUNDS', $env, 'Argon2id is the hasher; bcrypt settings are not used.');
        $this->assertSame('tests/bootstrap.php', (string) $xml['bootstrap']);
        $this->assertSame('false', (string) $xml['cacheResult'], 'The code tree is read-only in the test image.');
    }

    public function test_8_5_forced_values_are_in_effect(): void
    {
        foreach (self::FORCED as $name => $value) {
            $this->assertSame($value, (string) getenv($name), "getenv({$name})");
            $this->assertSame($value, $_ENV[$name] ?? null, "\$_ENV[{$name}]");
            $this->assertSame($value, $_SERVER[$name] ?? null, "\$_SERVER[{$name}]");
        }

        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('array', config('session.driver'));
        $this->assertSame('sync', config('queue.default'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('argon2id', config('hashing.driver'));

        // LOG_CHANNEL=null reaches config as PHP null; LogManager then uses the "null" channel in
        // tests, so nothing is written unless a test captures it (LogCapture).
        $this->assertNull(config('logging.default'));
        $handlers = Log::driver()->getLogger()->getHandlers();
        $this->assertCount(1, $handlers);
        $this->assertInstanceOf(NullHandler::class, $handlers[0]);
        $this->assertEquals(['memory' => 1024, 'time' => 1, 'threads' => 1], array_intersect_key(config('hashing.argon'), ['memory' => 0, 'time' => 0, 'threads' => 0]));
    }

    /**
     * ADR-19: the app container's variables cannot override the isolation values. Runs the check
     * above in a nested PHPUnit process whose environment points at a file database, a file cache
     * and production, as if the suite had been started in the app container.
     */
    public function test_8_5_container_variables_cannot_override_the_isolation_values(): void
    {
        $hostile = [
            'APP_ENV' => 'production',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => sys_get_temp_dir().'/minertest-hostile.sqlite',
            'DB_URL' => 'sqlite:///'.sys_get_temp_dir().'/minertest-hostile.sqlite',
            'CACHE_STORE' => 'file',
            'SESSION_DRIVER' => 'file',
            'LOG_CHANNEL' => 'stderr',
            'HASH_DRIVER' => 'bcrypt',
        ];

        $process = new SymfonyProcess(
            [PHP_BINARY, base_path('vendor/bin/phpunit'), '--configuration', base_path('phpunit.xml'),
                '--filter', '/::test_8_5_forced_values_are_in_effect$/', '--colors=never', '--no-progress'],
            base_path(),
            $hostile,
            null,
            120,
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('OK (1 test', $process->getOutput());
        $this->assertFileDoesNotExist($hostile['DB_DATABASE']);
    }

    public function test_8_5_each_test_gets_a_fresh_in_memory_database(): void
    {
        $this->assertTrue(Schema::hasTable('users'), 'Migrations ran against the in-memory database.');
        $this->assertSame(0, DB::table('users')->count());
    }

    /** NFR-3 and 8.5: a working key without a .env file; the environment file is never the project's. */
    public function test_8_5_app_key_works_without_a_dotenv_file(): void
    {
        $key = (string) config('app.key');

        $this->assertNotSame('', $key);
        $this->assertTrue(Encrypter::supported(base64_decode(substr($key, 7), true), config('app.cipher')));
        $this->assertSame('round trip', Crypt::decryptString(Crypt::encryptString('round trip')));

        $this->assertSame('/dev/null', app()->environmentFilePath(), 'Dotenv never reads base_path(".env") in tests.');

        $keyFile = getenv('APP_KEY_FILE');
        $expected = is_string($keyFile) && $keyFile !== '' && is_readable($keyFile)
            ? trim((string) file_get_contents($keyFile))
            : (string) getenv('APP_KEY');
        $this->assertSame($expected, $key, 'The key comes from the ephemeral key file or the bootstrap fallback.');
    }

    /** tests/bootstrap.php: a throwaway key only when no key is configured, and only in memory. */
    public function test_8_5_bootstrap_sets_a_throwaway_key_only_when_none_is_configured(): void
    {
        $dotenvExisted = file_exists(base_path('.env'));

        $first = $this->runBootstrap(['APP_KEY' => false, 'APP_KEY_FILE' => false]);
        $second = $this->runBootstrap(['APP_KEY' => false, 'APP_KEY_FILE' => false]);

        $this->assertMatchesRegularExpression('#\Abase64:[A-Za-z0-9+/]{43}=\z#', $first['getenv']);
        $this->assertSame(32, strlen(base64_decode(substr($first['getenv'], 7), true)));
        $this->assertSame([$first['getenv'], $first['getenv']], [$first['env'], $first['server']], 'putenv, $_ENV and $_SERVER agree.');
        $this->assertNotSame($first['getenv'], $second['getenv'], 'A new random key per process.');

        $keyFile = tempnam(sys_get_temp_dir(), 'minertest-key-');
        file_put_contents($keyFile, 'base64:'.base64_encode(str_repeat('k', 32)));

        try {
            $this->assertNull($this->runBootstrap(['APP_KEY' => false, 'APP_KEY_FILE' => $keyFile])['getenv'], 'A readable key file wins.');
            $this->assertMatchesRegularExpression('/\Abase64:/', (string) $this->runBootstrap(['APP_KEY' => false, 'APP_KEY_FILE' => $keyFile.'-missing'])['getenv'], 'An unreadable key file does not count.');
            $this->assertSame('base64:preset', $this->runBootstrap(['APP_KEY' => 'base64:preset', 'APP_KEY_FILE' => false])['getenv'], 'A configured key is kept.');
        } finally {
            unlink($keyFile);
        }

        $this->assertSame($dotenvExisted, file_exists(base_path('.env')), 'The bootstrap writes no .env file.');
    }

    /** 8.5: no `npm run build` is needed; @vite renders nothing in tests. */
    public function test_8_5_vite_assets_are_not_required(): void
    {
        $vite = app(Vite::class);
        $vite->useBuildDirectory('minertest-missing-build');

        $this->assertTrue((new ReflectionObject($vite))->isAnonymous(), 'The base TestCase called withoutVite().');
        $this->assertSame('', Blade::render("@vite(['resources/css/app.css'])"));
    }

    /** Out of scope: the app makes no outbound calls; tests turn any attempt into an error. */
    public function test_8_5_outbound_requests_and_unfaked_processes_are_refused(): void
    {
        try {
            Http::get('https://pool.example.com/');
            $this->fail('An outbound HTTP request was allowed.');
        } catch (StrayRequestException $e) {
            $this->assertStringContainsString('pool.example.com', $e->getMessage());
        }

        try {
            Process::run('id');
            $this->fail('An unfaked process was allowed to run.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('without a matching fake', $e->getMessage());
        }

        Process::fake(['echo *' => Process::result('faked output')]);
        $this->assertSame("faked output\n", Process::run('echo hello')->output(), 'Control: explicit fakes still work.');
    }

    /** @return array<string, array{0: string, 1: mixed, 2: string}> */
    public static function unsafeSettings(): array
    {
        return [
            'environment local' => ['env', 'local', 'the environment is "local"'],
            'database file' => ['database.connections.sqlite.database', '/tmp/minertest.sqlite', 'the database is not :memory:'],
            'database URL' => ['database.connections.sqlite.url', 'sqlite:///tmp/minertest.sqlite', 'DB_URL is set'],
            'mysql connection' => ['database.default', 'mysql', 'the default database connection is "mysql"'],
            'file cache' => ['cache.default', 'file', 'the cache store is "file"'],
        ];
    }

    #[DataProvider('unsafeSettings')]
    public function test_8_5_isolation_guard_refuses_unsafe_settings(string $setting, mixed $value, string $reason): void
    {
        self::assertIsolatedTestEnvironment($this->app);   // Control: the real settings pass.

        $original = $setting === 'env' ? $this->app['env'] : config($setting);

        try {
            $this->applySetting($setting, $value);
            self::assertIsolatedTestEnvironment($this->app);
            $this->fail("The guard accepted {$setting} = ".var_export($value, true).'.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        } finally {
            // RefreshDatabase rolls back on the default connection during tearDown.
            $this->applySetting($setting, $original);
        }
    }

    private function applySetting(string $setting, mixed $value): void
    {
        if ($setting === 'env') {
            $this->app['env'] = $value;
        } else {
            config([$setting => $value]);
        }
    }

    /**
     * The guard runs inside createApplication(), before setUpTraits() runs RefreshDatabase. Here the
     * environment loses its forced in-memory database, as if a container variable had won.
     */
    public function test_8_5_guard_stops_application_creation_before_any_migration(): void
    {
        $database = sys_get_temp_dir().'/minertest-guard-'.bin2hex(random_bytes(4)).'.sqlite';
        $saved = ['getenv' => getenv('DB_DATABASE'), 'env' => $_ENV['DB_DATABASE'] ?? null, 'server' => $_SERVER['DB_DATABASE'] ?? null];

        putenv('DB_DATABASE='.$database);
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $database;

        try {
            $this->createApplication();
            $this->fail('createApplication() accepted a file database.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('the database is not :memory:', $e->getMessage());
        } finally {
            putenv($saved['getenv'] === false ? 'DB_DATABASE' : 'DB_DATABASE='.$saved['getenv']);

            if ($saved['env'] === null) {
                unset($_ENV['DB_DATABASE']);
            } else {
                $_ENV['DB_DATABASE'] = $saved['env'];
            }

            if ($saved['server'] === null) {
                unset($_SERVER['DB_DATABASE']);
            } else {
                $_SERVER['DB_DATABASE'] = $saved['server'];
            }

            // The aborted application registered itself globally while booting; point back at ours.
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
            Model::setConnectionResolver($this->app['db']);
            Model::setEventDispatcher($this->app['events']);
        }

        $this->assertFileDoesNotExist($database);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test still runs on its in-memory database.');
    }

    /**
     * Require tests/bootstrap.php in a fresh PHP process with the given environment changes
     * (false removes a variable) and report what APP_KEY it ends up with.
     *
     * @param  array<string, string|false>  $env
     * @return array{getenv: string|null, env: string|null, server: string|null}
     */
    private function runBootstrap(array $env): array
    {
        $code = 'require '.var_export(base_path('tests/bootstrap.php'), true).';'
            .'echo json_encode(["getenv" => getenv("APP_KEY") ?: null, "env" => $_ENV["APP_KEY"] ?? null, "server" => $_SERVER["APP_KEY"] ?? null]);';

        $process = new SymfonyProcess([PHP_BINARY, '-r', $code], base_path(), $env, null, 30);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
