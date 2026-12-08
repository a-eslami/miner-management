<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Threat TH01 guard for 4.2: EVERY route with a {miner} parameter, whatever its method, answers
 * another user's miner exactly as it answers a miner that does not exist (404, same body and
 * content type, HTML and JSON, debug off and on), and leaves the miner and the audit log as they
 * were (task 13c; design "Threat model" TH01, "Traceability table" rows 4.2 and 4.3, ADR-12).
 *
 * The routes come from RouteInventory::withParameter('miner'), so a {miner} route added later is
 * checked without editing this test. The negative control registers test-only {miner} routes
 * without the policy and shows that the guard names each of them, each by the check it breaks.
 */
final class EveryMinerRouteTest extends TestCase
{
    use RefreshDatabase;

    /** RFC 5737. */
    private const CLIENT_IP = '203.0.113.31';

    /** Valid, and different from every current value, so a write that slipped through shows. */
    private const PAYLOAD = [
        'pool_url' => 'stratum+ssl://pool-2.example.com:4444',
        'name' => 'Taken over',
        'ip_address' => '192.0.2.200',
        'worker_name' => 'taken.over',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    }

    #[Group('req-4.2')]
    #[Group('req-4.3')]
    public function test_4_2_every_miner_route_answers_another_users_miner_like_a_missing_one(): void
    {
        $routes = RouteInventory::withParameter('miner');
        $names = $routes->map(fn (RoutingRoute $route): ?string => $route->getName())->all();

        // Not vacuous: the known {miner} routes are in the inventory.
        $this->assertContains('miners.show', $names);
        $this->assertContains('miners.pool-url.update', $names);

        $violations = $this->probeEveryMinerRoute();

        $this->assertSame([], $violations, "Every {miner} route must answer another user's miner like a missing one:\n"
            .json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Negative control: three test-only {miner} routes without the policy. Each breaks a different
     * check, and the guard reports exactly those three routes, each for its own reason:
     *   - leak:  shows the miner (status and body differ from a missing miner);
     *   - write: changes the miner, then answers 404 (the response alone would pass);
     *   - audit: adds an audit entry, then answers 404 (the response alone would pass).
     */
    #[Group('req-4.2')]
    public function test_4_2_guard_fails_for_a_miner_route_without_the_policy(): void
    {
        Route::middleware(['web', 'auth'])->get('miners/{miner}/test-leak', fn (Miner $miner) => 'Miner: '.$miner->name);
        Route::middleware(['web', 'auth'])->patch('miners/{miner}/test-write', function (Miner $miner) {
            $miner->forceFill(['name' => 'Renamed by test route'])->save();
            abort(404);
        });
        Route::middleware(['web', 'auth'])->post('miners/{miner}/test-audit', function (Miner $miner) {
            PoolChangeLog::query()->create([
                'miner_id' => $miner->id,
                'user_id' => $miner->user_id,
                'old_pool_url' => $miner->pool_url,
                'new_pool_url' => $miner->pool_url,
                'ip_address' => '192.0.2.250',
            ]);
            abort(404);
        });

        $violations = $this->probeEveryMinerRoute();

        $this->assertSame(
            ['GET miners/{miner}/test-leak', 'PATCH miners/{miner}/test-write', 'POST miners/{miner}/test-audit'],
            array_keys($violations),
            'Exactly the routes without the policy are reported; the real routes still pass.',
        );

        $leak = implode("\n", $violations['GET miners/{miner}/test-leak']);
        $this->assertStringContainsString('another user\'s miner got 200', $leak);
        $this->assertStringContainsString('body differs', $leak);

        $this->assertSame(['the miner row changed'], $violations['PATCH miners/{miner}/test-write']);
        $this->assertSame(['the audit log changed'], $violations['POST miners/{miner}/test-audit']);
    }

    /**
     * Send every method of every {miner} route as an intruder, for another user's miner and for an
     * id with no miner, and collect what differs.
     *
     * Per route: debug off and on, HTML and JSON, so 4 requests for the foreign miner and 4 for
     * the missing one. A pool change request counts against the intruder's 5 per minute (4.8), so
     * time moves on 61 seconds after each round of 4: no 429 can stand in for a 404.
     *
     * @return array<string, list<string>> violations by "METHOD uri"; empty when all is well
     */
    private function probeEveryMinerRoute(): array
    {
        $routes = RouteInventory::withParameter('miner');
        $this->assertNotEmpty($routes);

        $violations = [];

        foreach ($routes as $route) {
            foreach (array_values(array_diff($route->methods(), ['HEAD'])) as $method) {
                $key = $method.' '.$route->uri();
                $found = $this->probe($route, $method);

                if ($found !== []) {
                    $violations[$key] = $found;
                }
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private function probe(RoutingRoute $route, string $method): array
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create([
            'name' => 'Owner rig 77',
            'ip_address' => '192.0.2.77',
            'pool_url' => 'stratum+tcp://pool-77.example.com:3333',
            'worker_name' => 'owner.rig77',
        ]);
        PoolChangeLog::factory()->forMiner($miner)->create(['created_at' => now()->subDay()]);
        $missingId = (int) Miner::query()->max('id') + 1000;

        $minerBefore = (array) DB::table('miners')->where('id', $miner->id)->first();
        $auditBefore = DB::table('pool_change_logs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();

        // Later than the rows' timestamps, so any write to the miner would also move updated_at.
        $this->travel(1)->minutes();

        $problems = [];

        foreach ($route->parameterNames() as $parameter) {
            if ($parameter !== 'miner' && ! str_contains($route->uri(), '{'.$parameter.'?}')) {
                $problems[] = "required parameter {{$parameter}} cannot be filled: extend this test";
            }
        }

        if ($problems !== []) {
            return $problems;
        }

        $data = $method === 'GET' ? [] : self::PAYLOAD;

        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);

            foreach ([false, true] as $json) {
                $label = ($json ? 'JSON' : 'HTML').', debug '.($debug ? 'on' : 'off');
                $headers = $json ? ['Accept' => 'application/json'] : ['Accept' => 'text/html'];

                $this->actingAs($intruder)->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
                $missing = $this->call($method, $this->uriFor($route, $missingId), $data, [], [], $this->serverHeaders($headers));
                $this->actingAs($intruder)->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
                $foreign = $this->call($method, $this->uriFor($route, $miner->id), $data, [], [], $this->serverHeaders($headers));

                if ($missing->getStatusCode() !== 404) {
                    $problems[] = "{$label}: a missing miner got {$missing->getStatusCode()}, not 404";
                }

                if ($foreign->getStatusCode() !== 404) {
                    $problems[] = "{$label}: another user's miner got {$foreign->getStatusCode()}, not 404";
                }

                if ((string) $missing->getContent() !== (string) $foreign->getContent()) {
                    $problems[] = "{$label}: the body differs from a missing miner's";
                }

                if ($missing->headers->get('Content-Type') !== $foreign->headers->get('Content-Type')) {
                    $problems[] = "{$label}: the content type differs from a missing miner's";
                }

                foreach (['Owner rig 77', 'pool-77.example.com', 'owner.rig77', '192.0.2.77'] as $detail) {
                    if (str_contains((string) $foreign->getContent(), $detail)) {
                        $problems[] = "{$label}: the response shows the miner's {$detail}";
                    }
                }
            }

            // A new rate-limit window for the next round.
            $this->travel(61)->seconds();
        }

        config(['app.debug' => false]);

        if ((array) DB::table('miners')->where('id', $miner->id)->first() !== $minerBefore) {
            $problems[] = 'the miner row changed';
        }

        if (DB::table('pool_change_logs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all() !== $auditBefore) {
            $problems[] = 'the audit log changed';
        }

        return array_values(array_unique($problems));
    }

    private function uriFor(RoutingRoute $route, int $minerId): string
    {
        return '/'.ltrim(preg_replace('/\{[^}]+\?\}/', '', str_replace('{miner}', (string) $minerId, $route->uri())) ?? '', '/');
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string> the headers as server variables, for call()
     */
    private function serverHeaders(array $headers): array
    {
        $server = ['REMOTE_ADDR' => self::CLIENT_IP];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}
