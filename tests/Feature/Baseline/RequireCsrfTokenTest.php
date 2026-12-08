<?php

namespace Tests\Feature\Baseline;

use App\Http\Middleware\RequireCsrfToken;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 4: a CSRF token is always required (NFR-1, ADR-14), and a signed-out visitor whose form
 * expired on a sign-in-only route is sent to the sign-in page (4.4). CSRF is re-enabled per test
 * with withRealCsrfProtection(); the traceability test over every real route comes in task 11.
 */
final class RequireCsrfTokenTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'minertest-csrf-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function () {
            Route::post('/__baseline/form', fn () => 'posted')->name('baseline.form');
            Route::middleware('auth')->patch('/__baseline/miners/{id}/pool-url', fn () => 'changed')->name('baseline.protected');
        });
    }

    #[Group('req-nfr1')]
    public function test_nfr1_web_group_runs_require_csrf_token_instead_of_the_framework_class(): void
    {
        $web = app(HttpKernel::class)->getMiddlewareGroups()['web'];

        $this->assertContains(RequireCsrfToken::class, $web);
        $this->assertNotContains(PreventRequestForgery::class, $web);
        $this->assertTrue(is_subclass_of(RequireCsrfToken::class, PreventRequestForgery::class));
    }

    #[Group('req-nfr1')]
    public function test_nfr1_post_without_a_token_gets_419(): void
    {
        $this->withRealCsrfProtection();

        $this->post('/__baseline/form')
            ->assertStatus(419)
            ->assertSeeText('This page expired. Reload it and try again.')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->post('/__baseline/form', ['_token' => 'wrong-token'])->assertStatus(419);
    }

    /** Laravel 13 alone would accept this request: PreventRequestForgery::hasValidOrigin(). */
    #[Group('req-nfr1')]
    public function test_nfr1_same_origin_fetch_metadata_without_a_token_gets_419(): void
    {
        $this->withRealCsrfProtection();

        $this->post('/__baseline/form', [], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);
        $this->post('/__baseline/form', [], ['Sec-Fetch-Site' => 'same-site'])->assertStatus(419);
        $this->withSession(['_token' => self::TOKEN])
            ->post('/__baseline/form', ['_token' => 'wrong-token'], ['Sec-Fetch-Site' => 'same-origin'])
            ->assertStatus(419);
    }

    #[Group('req-nfr1')]
    public function test_nfr1_control_a_matching_token_passes(): void
    {
        $this->withRealCsrfProtection();

        $this->withSession(['_token' => self::TOKEN])
            ->post('/__baseline/form', ['_token' => self::TOKEN])
            ->assertOk()
            ->assertSeeText('posted');

        $this->withSession(['_token' => self::TOKEN])
            ->post('/__baseline/form', [], ['X-CSRF-TOKEN' => self::TOKEN, 'Sec-Fetch-Site' => 'same-origin'])
            ->assertOk();
    }

    #[Group('req-4.4')]
    public function test_4_4_signed_out_visitor_without_a_token_on_a_sign_in_route_is_sent_to_sign_in(): void
    {
        $this->withRealCsrfProtection();

        $response = $this->patch('/__baseline/miners/1/pool-url', ['pool_url' => 'stratum+tcp://pool.example.com:3333']);

        $response->assertRedirect(route('login'));
        $response->assertSessionMissing('url.intended');
        $response->assertHeader('X-Frame-Options', 'DENY');

        $this->patchJson('/__baseline/miners/1/pool-url')
            ->assertStatus(401)
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    #[Group('req-4.4')]
    #[Group('req-nfr1')]
    public function test_4_4_signed_in_user_without_a_token_still_gets_419(): void
    {
        $this->withRealCsrfProtection();

        $this->actingAs(User::factory()->create())
            ->patch('/__baseline/miners/1/pool-url')
            ->assertStatus(419)
            ->assertSeeText('This page expired. Reload it and try again.');
    }
}
