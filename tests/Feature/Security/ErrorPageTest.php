<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Requirement 10.2: with debug mode off, an unhandled exception gives a generic error page with no
 * exception message, stack trace, SQL, file path or configuration value (task 11c; design
 * "Error handling", traceability row 10.2).
 *
 * The routes exist only in this test. The exception message carries a marker, a file path and
 * two configuration values (the app key and a value this test sets), so the page is checked for
 * every kind of leak 10.2 names. Control: with debug on, the same JSON response does carry them,
 * so their absence with debug off is meaningful.
 */
final class ErrorPageTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'minertest-10-2-marker-5d1e';

    private const CONFIG_VALUE = 'minertest-config-value-77c0';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false, 'services.minertest.secret' => self::CONFIG_VALUE]);
        $this->assertNotEmpty(config('app.key'), 'Precondition: the app key is set, so its absence below means something.');

        Route::middleware('web')->group(function (): void {
            Route::get('/__security/explode', static fn () => throw new RuntimeException(
                self::MARKER.' in '.base_path('app/Secrets/Vault.php').' key='.config('app.key').' value='.config('services.minertest.secret'),
            ))->name('security.explode');
            Route::get('/__security/bad-sql', static fn () => DB::select('select minertest_secret_column from minertest_missing_table where token = ?', [self::MARKER]))
                ->name('security.bad-sql');
        });
    }

    #[Group('req-10.2')]
    public function test_10_2_unhandled_exception_shows_generic_page(): void
    {
        foreach ([null, User::factory()->create()] as $actor) {
            $this->freshBrowser();
            if ($actor !== null) {
                $this->actingAs($actor);
            }

            $response = $this->get('/__security/explode')->assertStatus(500);

            $response->assertSeeText('Something went wrong.');
            $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
            $this->assertNoLeak($response);
        }
    }

    #[Group('req-10.2')]
    public function test_10_2_unhandled_exception_json_is_generic(): void
    {
        $response = $this->getJson('/__security/explode')->assertStatus(500);

        $response->assertExactJson(['message' => 'Server Error']);
        $this->assertNoLeak($response);
    }

    #[Group('req-10.2')]
    public function test_10_2_database_error_shows_no_sql(): void
    {
        foreach ([$this->get('/__security/bad-sql'), $this->getJson('/__security/bad-sql')] as $response) {
            $response->assertStatus(500);
            $this->assertNoLeak($response);

            foreach (['minertest_missing_table', 'minertest_secret_column', 'SQLSTATE', 'select ', 'sqlite', 'QueryException'] as $sql) {
                $this->assertStringNotContainsStringIgnoringCase($sql, (string) $response->getContent());
            }
        }
    }

    /** Control: the leaks checked above are real ones; debug mode shows them. */
    #[Group('req-10.2')]
    public function test_10_2_control_debug_mode_would_show_the_details(): void
    {
        config(['app.debug' => true]);

        $body = (string) $this->getJson('/__security/explode')->assertStatus(500)->getContent();

        $this->assertStringContainsString(self::MARKER, $body);
        $this->assertStringContainsString('RuntimeException', $body);
        $this->assertStringContainsString(self::CONFIG_VALUE, $body);
        $this->assertStringContainsString('ErrorPageTest.php', $body, 'The trace names the file.');

        $sql = (string) $this->getJson('/__security/bad-sql')->assertStatus(500)->getContent();
        $this->assertStringContainsString('minertest_missing_table', $sql);
    }

    private function assertNoLeak(TestResponse $response): void
    {
        $body = (string) $response->getContent();

        $forbidden = [
            'marker' => self::MARKER,
            'exception class' => 'RuntimeException',
            'exception' => 'Exception',
            'app key' => (string) config('app.key'),
            'config value' => self::CONFIG_VALUE,
            'base path' => base_path(),
            'thrown-from path' => 'app/Secrets/Vault.php',
            'test file' => 'ErrorPageTest',
            'php file' => '.php',
            'vendor path' => 'vendor/',
            'stack trace' => 'Stack trace',
            'trace frame' => '#0 ',
            'trace key' => '"trace"',
            'line key' => '"line"',
        ];

        foreach ($forbidden as $what => $text) {
            $this->assertStringNotContainsString($text, $body, "The error response shows no {$what}.");
        }
    }
}
