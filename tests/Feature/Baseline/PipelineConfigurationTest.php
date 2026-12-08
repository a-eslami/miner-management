<?php

namespace Tests\Feature\Baseline;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 4: the rest of the HTTP pipeline and configuration baseline.
 */
final class PipelineConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function () {
            Route::post('/__baseline/echo', fn (Request $request) => $request->all())->name('baseline.echo');
            Route::post('/__baseline/invalid', function () {
                throw ValidationException::withMessages(['code' => 'The code is invalid.']);
            })->name('baseline.invalid');
        });
    }

    /** No file server for the local disk: no GET or PUT storage/{path} routes (TS8 item 9). */
    #[Group('req-7.7')]
    public function test_7_7_no_storage_file_server_routes(): void
    {
        $this->assertFalse(config('filesystems.disks.local.serve'));

        $storage = RouteInventory::routes()->filter(
            fn (RoutingRoute $route) => str_starts_with($route->uri(), 'storage')
                || in_array($route->getName(), ['storage.local', 'storage.local.upload'], true),
        );

        $this->assertSame([], $storage->map(fn (RoutingRoute $route) => RouteInventory::describe($route))->values()->all());

        $this->get('/storage/private.txt')->assertNotFound();
    }

    /** ADR-16: pool_url and worker_name reach validation exactly as sent; other fields are trimmed. */
    #[Group('req-5.5')]
    #[Group('req-3.6')]
    public function test_5_5_pool_url_and_worker_name_are_not_trimmed(): void
    {
        $this->post('/__baseline/echo', [
            'pool_url' => ' stratum+tcp://pool.example.com:3333 ',
            'worker_name' => " rig01\t",
            'name' => '  Rig 01  ',
            'ip_address' => ' 192.0.2.10 ',
        ])->assertOk()->assertExactJson([
            'pool_url' => ' stratum+tcp://pool.example.com:3333 ',
            'worker_name' => " rig01\t",
            'name' => 'Rig 01',
            'ip_address' => '192.0.2.10',
        ]);
    }

    /** NFR-4: 2FA codes and passwords are never flashed back with old input. */
    #[Group('req-nfr4')]
    public function test_nfr4_codes_and_passwords_are_not_flashed_with_old_input(): void
    {
        $response = $this->from('/two-factor-challenge')->post('/__baseline/invalid', [
            'code' => '123456',
            'recovery_code' => 'abcde-fghij',
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
            'current_password' => 'old password value',
            'email' => 'alice@example.com',
        ]);

        $response->assertRedirect('/two-factor-challenge');
        $response->assertSessionHasErrors('code');
        $this->assertSame(['email' => 'alice@example.com'], session()->getOldInput());
    }

    public function test_baseline_models_are_strict_outside_production(): void
    {
        $this->assertFalse($this->app->isProduction());
        $this->assertTrue(Model::preventsLazyLoading());
        $this->assertTrue(Model::preventsSilentlyDiscardingAttributes());
        $this->assertTrue(Model::preventsAccessingMissingAttributes());
    }

    /** NFR-12 and NFR-3: no Composer script installs packages from the network or makes a key. */
    #[Group('req-nfr12')]
    public function test_nfr12_composer_has_no_setup_or_dev_scripts(): void
    {
        $scripts = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR)['scripts'];

        $this->assertArrayNotHasKey('setup', $scripts);
        $this->assertArrayNotHasKey('dev', $scripts);

        foreach (['test', 'post-autoload-dump', 'post-update-cmd'] as $kept) {
            $this->assertArrayHasKey($kept, $scripts);
        }

        foreach ($scripts as $name => $commands) {
            foreach ((array) $commands as $command) {
                $this->assertStringNotContainsString('npm install', (string) $command, $name);
            }
        }
    }
}
