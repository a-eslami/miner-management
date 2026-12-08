<?php

namespace Tests\Feature\Baseline;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 4, 4.2: one 404 for every cause, so "not yours" cannot be told from "does not exist"
 * (design "API contracts" > Conventions; Verified facts 18). The causes here use test-only routes;
 * MinerPolicy itself comes in task 8.
 */
final class UniformNotFoundTest extends TestCase
{
    use RefreshDatabase;

    /** Words a cause-specific body would contain. */
    private const LEAKS = ['No query results', 'App\\Models', 'User', 'owned by', 'abort-message', 'Exception', 'Not Found'];

    protected function setUp(): void
    {
        parent::setUp();

        // What MinerPolicy will do for another user's miner (ADR-12).
        Gate::define('baseline-view-thing', fn (User $user) => Response::denyAsNotFound('Thing 7 is owned by user 2.'));

        Route::middleware('web')->group(function () {
            Route::get('/__baseline/users/{user}', fn (User $user) => 'found user '.$user->id)->name('baseline.user');
            Route::middleware(['auth', 'can:baseline-view-thing'])->get('/__baseline/things/7', fn () => 'thing 7')->name('baseline.thing');
            Route::get('/__baseline/aborted', fn () => abort(404, 'abort-message'))->name('baseline.aborted');
        });
    }

    /** @return array<string, array{bool}> */
    public static function formats(): array
    {
        return ['HTML' => [false], 'JSON' => [true]];
    }

    #[DataProvider('formats')]
    #[Group('req-4.2')]
    public function test_4_2_not_found_is_identical_for_every_cause_with_debug_on_and_off(bool $json): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $headers = $json ? ['Accept' => 'application/json'] : [];

        $this->get('/__baseline/users/'.$user->id, $headers)->assertOk();   // Control: an existing model is found.

        $bodies = [];

        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);

            $causes = [
                'unknown URL' => '/__baseline/no-such-page',
                'missing model' => '/__baseline/users/'.($user->id + 1000),
                'denyAsNotFound' => '/__baseline/things/7',
                'abort(404)' => '/__baseline/aborted',
            ];

            foreach ($causes as $cause => $uri) {
                $label = $cause.($debug ? ', debug on' : ', debug off');
                $response = $this->get($uri, $headers);

                $response->assertNotFound();
                $this->assertStringStartsWith($json ? 'application/json' : 'text/html', (string) $response->headers->get('Content-Type'), $label);

                $bodies[$label] = (string) $response->getContent();
            }
        }

        $first = reset($bodies);

        foreach ($bodies as $label => $body) {
            $this->assertSame($first, $body, $label.' has the same body as the others.');
        }

        if ($json) {
            $this->assertSame(['message' => 'Not found.'], json_decode($first, true, flags: JSON_THROW_ON_ERROR));
        } else {
            $this->assertStringContainsString('Page not found.', $first);
            $this->assertStringContainsString('<html lang="en">', $first);
        }

        foreach (self::LEAKS as $leak) {
            $this->assertStringNotContainsString($leak, $first);
        }
    }
}
