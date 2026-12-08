<?php

namespace Tests\Feature\Baseline;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

/**
 * Task 4: generic error pages (10.2; design "Error handling"). Every page has fixed text, the
 * NFR-2 headers, and nothing from the exception. The full traceability test is task 11's.
 */
final class ErrorPagesTest extends TestCase
{
    private const MARKER = 'minertest-marker-'.ImageFixtures::MARKER;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function () {
            Route::get('/__baseline/explode', fn () => throw new RuntimeException(self::MARKER.' at '.base_path('app/Secret.php')))
                ->name('baseline.explode');
            Route::get('/__baseline/bad-sql', fn () => DB::select('select minertest_column from minertest_missing_table'))
                ->name('baseline.bad-sql');
            Route::middleware('throttle:1,1')->get('/__baseline/limited', fn () => 'ok')->name('baseline.limited');
            Route::get('/__baseline/forbidden', fn () => abort(403, self::MARKER))->name('baseline.forbidden');
            Route::get('/__baseline/gone', fn () => abort(410, self::MARKER))->name('baseline.gone');
            Route::get('/__baseline/page', fn () => 'page')->name('baseline.page');
        });
    }

    #[Group('req-10.2')]
    public function test_10_2_unhandled_exception_shows_a_generic_page_with_debug_off(): void
    {
        $response = $this->get('/__baseline/explode')->assertStatus(500);

        $response->assertSeeText('Something went wrong.');
        $this->assertGeneric($response);

        $this->getJson('/__baseline/explode')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    }

    #[Group('req-10.2')]
    public function test_10_2_database_error_page_shows_no_sql(): void
    {
        $response = $this->get('/__baseline/bad-sql')->assertStatus(500);

        $response->assertSeeText('Something went wrong.');
        $this->assertGeneric($response);

        foreach (['minertest_missing_table', 'minertest_column', 'SQLSTATE', 'select'] as $sql) {
            $this->assertStringNotContainsString($sql, (string) $response->getContent());
        }
    }

    #[Group('req-10.2')]
    #[Group('req-nfr2')]
    public function test_10_2_other_error_statuses_use_the_fixed_pages(): void
    {
        $this->freezeTime();

        $this->get('/__baseline/limited')->assertOk();
        $limited = $this->get('/__baseline/limited')->assertStatus(429);
        $limited->assertSeeText('Too many attempts. Try again in 60 seconds.');
        $this->assertGeneric($limited);

        $forbidden = $this->get('/__baseline/forbidden')->assertStatus(403);
        $forbidden->assertSeeText('This request could not be completed.');
        $this->assertGeneric($forbidden);

        $gone = $this->get('/__baseline/gone')->assertStatus(410);
        $gone->assertSeeText('This request could not be completed.');
        $this->assertGeneric($gone);
    }

    /** Maintenance mode answers with the app's 503 page; the health check keeps answering. */
    #[Group('req-10.2')]
    public function test_10_2_maintenance_mode_uses_the_fixed_page_and_up_still_answers(): void
    {
        $this->app->instance(MaintenanceMode::class, new class implements MaintenanceMode
        {
            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return true;
            }

            public function data(): array
            {
                return ['status' => 503];
            }
        });

        $down = $this->get('/__baseline/page')->assertStatus(503);
        $down->assertSeeText('The service is unavailable right now. Try again later.');
        $this->assertGeneric($down);

        $this->get('/up')->assertOk()->assertContent('OK');
    }

    /**
     * Every error page the framework ships is replaced by one of ours, and our views never print
     * anything from the exception: only 429 reads it, for the numeric Retry-After header.
     */
    #[Group('req-10.2')]
    public function test_10_2_app_error_views_replace_every_framework_error_view(): void
    {
        $framework = collect(File::files(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views')))
            ->map(fn ($file) => $file->getFilename())
            ->filter(fn (string $name) => preg_match('/\A\d{3}\.blade\.php\z/', $name) === 1);

        $this->assertNotEmpty($framework);

        foreach ($framework as $name) {
            $this->assertFileExists(resource_path('views/errors/'.$name));
        }

        foreach (['4xx', '5xx'] as $fallback) {
            $this->assertFileExists(resource_path('views/errors/'.$fallback.'.blade.php'));
        }

        foreach (File::files(resource_path('views/errors')) as $file) {
            $source = $file->getContents();

            foreach (['{!!', 'getMessage', 'getFile', 'getTrace', 'config(', 'env(', '<script', '<style', 'style=', '<link', 'http'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, $file->getFilename());
            }

            if ($file->getFilename() !== '429.blade.php') {
                $this->assertStringNotContainsString('$exception', $source, $file->getFilename());
            }
        }
    }

    private function assertGeneric(TestResponse $response): void
    {
        $body = (string) $response->getContent();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertTrue($response->headers->has('Content-Security-Policy'));

        $this->assertStringContainsString('<html lang="en">', $body);
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $body);
        $this->assertStringNotContainsString(base_path(), $body);
        $this->assertStringNotContainsString('.php', $body);
        $this->assertStringNotContainsString('Exception', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('style=', $body);
        $this->assertDoesNotMatchRegularExpression('#\b(src|href)\s*=\s*["\']?(https?:)?//#i', $body, 'Nothing is loaded from another origin.');
    }
}
