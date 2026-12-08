<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\TestCase as FrameworkTestCase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use PhpToken;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Tests\TestCase;

/**
 * Out of scope: the app makes no outbound network calls (task 11c; design TS6 "Out-of-scope
 * guard", traceability row "OOS no outbound calls").
 *
 * In the suite, the base TestCase makes every HTTP client request and every process throw unless a
 * test fakes it; this test checks that guard and that every app-booting test class gets it. A
 * static scan of app/ finds no raw network call, no URL and no Password::uncompromised() (which
 * asks the Have I Been Pwned API). Comments are left out of the scan: they explain why those
 * calls are not used.
 */
final class NoOutboundCallsTest extends TestCase
{
    /** Functions that open a network connection without the HTTP client. */
    private const FORBIDDEN_FUNCTIONS = [
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_connect', 'socket_create',
        'ftp_connect', 'ftp_ssl_connect', 'ldap_connect', 'mail', 'get_headers', 'dns_get_record',
    ];

    /** Names whose use means an outbound call or an HTTP client. */
    private const FORBIDDEN_NAMES = ['uncompromised', 'GuzzleHttp', 'Facades\\Http', 'SoapClient', 'NotPwnedVerifier', 'UncompromisedVerifier'];

    #[Group('req-oos')]
    public function test_stray_http_requests_and_processes_throw_in_every_test(): void
    {
        $this->assertTrue(Http::preventingStrayRequests(), 'The base TestCase turned stray requests off.');

        try {
            Http::get('https://pool.example.com/minertest');
            $this->fail('A stray request was sent.');
        } catch (StrayRequestException $e) {
            $this->assertStringContainsString('https://pool.example.com/minertest', $e->getMessage());
        }

        try {
            Process::run('true');
            $this->fail('A stray process ran.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('without a matching fake', $e->getMessage());
        }

        // The app's password rule checks passwords offline: validating one sends no request.
        $this->assertTrue(Validator::make(['password' => 'violet-anchor-47-maple'], ['password' => [Password::default()]])->passes());
        Http::assertNothingSent();
    }

    /**
     * Every test class that boots the application extends Tests\TestCase, whose setUp() installs
     * the guard; none overrides setUp() without calling the parent, and none turns the guard off.
     */
    #[Group('req-oos')]
    public function test_every_app_booting_test_class_gets_the_guard(): void
    {
        $base = (string) file_get_contents(base_path('tests/TestCase.php'));
        $this->assertStringContainsString('Http::preventStrayRequests();', $base);
        $this->assertStringContainsString('Process::preventStrayProcesses();', $base);

        $booting = 0;
        $problems = [];

        foreach ($this->phpFiles(base_path('tests')) as $path) {
            if (! str_ends_with($path, 'Test.php')) {
                continue;
            }

            $class = 'Tests\\'.str_replace(['/', '.php'], ['\\', ''], substr($path, strlen(base_path('tests/'))));
            $this->assertTrue(class_exists($class), "{$class} is autoloadable.");
            $source = (string) file_get_contents($path);

            // Built from parts, so this file does not match its own check.
            if (str_contains($source, implode('', ['preventStrayRequests', '(false)'])) || str_contains($source, implode('', ['allowStray', 'Requests']))) {
                $problems[] = "{$class} turns the stray-request guard off";
            }

            if (! is_subclass_of($class, FrameworkTestCase::class)) {
                continue;
            }

            $booting++;

            if (! is_subclass_of($class, TestCase::class)) {
                $problems[] = "{$class} boots the app without Tests\\TestCase";
            }

            $setUp = (new ReflectionClass($class))->getMethod('setUp');
            if ($setUp->getDeclaringClass()->getName() === $class && ! str_contains($source, 'parent::setUp()')) {
                $problems[] = "{$class} overrides setUp() without parent::setUp()";
            }
        }

        $this->assertSame([], $problems);
        $this->assertGreaterThan(50, $booting, 'Control: the scan found the feature test classes.');
    }

    #[Group('req-oos')]
    public function test_app_code_makes_no_network_calls(): void
    {
        $files = $this->phpFiles(base_path('app'));
        $this->assertGreaterThan(20, count($files), 'Control: the scan found the app code.');

        $found = [];

        foreach ($files as $path) {
            foreach ($this->networkCalls((string) file_get_contents($path)) as $call) {
                $found[] = str_replace(base_path().'/', '', $path).': '.$call;
            }
        }

        $this->assertSame([], $found);
    }

    /** The scanner itself: it flags each kind of call, and ignores comments. */
    #[Group('req-oos')]
    public function test_scanner_flags_network_calls_and_ignores_comments(): void
    {
        $code = <<<'PHP'
            <?php
            $a = curl_init('x');
            $b = \fsockopen('127.0.0.1', 80);
            $c = stream_socket_client('tcp://x:1');
            $d = file_get_contents( "https://example.com/" );
            $e = Password::min(12)->uncompromised();
            $f = \Illuminate\Support\Facades\Http::get('/x');
            $g = fopen('http://example.com/', 'r');
            PHP;
        $this->assertCount(7, $this->networkCalls($code), implode("\n", $this->networkCalls($code)));

        $comments = <<<'PHP'
            <?php
            // curl_init(), fsockopen() and Password::uncompromised() are not used: no network.
            /** file_get_contents('https://example.com') would call out. */
            $path = file_get_contents($local);
            $ok = Password::min(12);
            PHP;
        $this->assertSame([], $this->networkCalls($comments));
    }

    /**
     * Calls in PHP code (comments dropped) that reach the network.
     *
     * @return list<string>
     */
    private function networkCalls(string $source): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG]),
        ));
        $found = [];

        foreach ($tokens as $i => $token) {
            $text = $token->text;
            $name = strtolower(ltrim($text, '\\'));
            $next = $tokens[$i + 1]->text ?? '';

            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])) {
                if ($next === '(' && (str_starts_with($name, 'curl_') || in_array($name, self::FORBIDDEN_FUNCTIONS, true))) {
                    $found[] = "{$text}()";
                }

                foreach (self::FORBIDDEN_NAMES as $forbidden) {
                    if (str_contains(strtolower($text), strtolower($forbidden))) {
                        $found[] = $text;
                    }
                }
            }

            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                && preg_match('#\b(https?|ftps?|wss?)://#i', $text) === 1) {
                $found[] = 'URL '.$text;
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> every .php file under the directory */
    private function phpFiles(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            /** @var SplFileInfo $file */
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
