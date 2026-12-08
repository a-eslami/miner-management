<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\User;
use App\Policies\MinerPolicy;
use App\Support\SecurityLog;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 8: only the owner can open a miner (4.2, ADR-12). Another user's miner gets the same 404 as
 * a miner that does not exist, and that denial alone is written to the security log (NFR-5).
 * The traceability tests, including every {miner} route, come in task 13.
 */
final class MinerOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_IP = '203.0.113.7';

    /** @return array<string, array{bool}> */
    public static function formats(): array
    {
        return ['HTML' => [false], 'JSON' => [true]];
    }

    #[DataProvider('formats')]
    #[Group('req-4.2')]
    #[Group('req-nfr5')]
    public function test_4_2_another_users_miner_gets_the_same_404_as_a_missing_miner_and_is_logged_once(bool $json): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['name' => 'Owner rig']);
        $missingId = $miner->id + 1000;
        $headers = $json ? ['Accept' => 'application/json'] : [];

        $logs = LogCapture::start();
        $this->actingAs($intruder)->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);

        $bodies = [];

        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);

            $missing = $this->get(route('miners.show', $missingId), $headers)->assertNotFound();
            $notOwned = $this->get(route('miners.show', $miner), $headers)->assertNotFound();

            $this->assertSame((string) $missing->getContent(), (string) $notOwned->getContent(), 'debug '.($debug ? 'on' : 'off'));
            $this->assertSame($missing->headers->get('Content-Type'), $notOwned->headers->get('Content-Type'));
            $bodies[] = (string) $notOwned->getContent();
        }

        $this->assertSame($bodies[0], $bodies[1], 'The same with debug on and off.');
        $this->assertStringNotContainsString('Owner rig', $bodies[0]);

        if ($json) {
            $this->assertSame(['message' => 'Not found.'], json_decode($bodies[0], true, flags: JSON_THROW_ON_ERROR));
        } else {
            $this->assertStringContainsString('Page not found.', $bodies[0]);
        }

        // One record per denied request (two: debug off and on), none for the missing miner.
        $records = $logs->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED);
        $this->assertCount(2, $records);

        foreach ($records as $record) {
            $this->assertSame([
                'event' => 'miner.access_denied',
                'user_id' => $intruder->id,
                'ip' => self::CLIENT_IP,
                'route' => 'miners.show',
                'method' => 'GET',
                'reason' => 'not_owner',
                'miner_id' => $miner->id,
            ], $record->context, 'Exactly these keys and values, nothing from the request.');
            $this->assertSame([], $record->extra);
        }

        $this->assertCount(2, $logs->records('security'), 'No other security record.');
        $this->assertSame([], $logs->records('default'));
    }

    #[Group('req-4.2')]
    #[Group('req-nfr5')]
    public function test_4_2_each_denied_request_writes_exactly_one_record_and_the_owner_none(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['name' => 'Owner rig']);

        $logs = LogCapture::start(['security']);

        $this->actingAs($intruder)->get(route('miners.show', $miner))->assertNotFound();
        $this->assertCount(1, $logs->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED));

        // Control: the owner opens it, and nothing is logged.
        $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk()->assertSeeText('Owner rig');
        $this->assertCount(1, $logs->records('security'));
    }

    #[Group('req-4.2')]
    public function test_4_2_the_policy_allows_only_the_owner_to_view_and_update(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create();

        $this->assertInstanceOf(MinerPolicy::class, Gate::getPolicyFor($miner));

        foreach (['view', 'update'] as $ability) {
            $this->assertTrue(Gate::forUser($owner)->inspect($ability, $miner)->allowed(), $ability);

            $denied = Gate::forUser($intruder)->inspect($ability, $miner);
            $this->assertInstanceOf(Response::class, $denied);
            $this->assertTrue($denied->denied(), $ability);
            $this->assertSame(404, $denied->status(), $ability.': denied as not found');
        }
    }

    #[Group('req-4.2')]
    public function test_4_2_the_miner_page_needs_sign_in_and_the_can_middleware(): void
    {
        $miner = Miner::factory()->create();

        $this->get(route('miners.show', $miner))->assertRedirect(route('login'));

        $route = app('router')->getRoutes()->getByName('miners.show');
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertContains('can:view,miner', $route->gatherMiddleware());
    }
}
