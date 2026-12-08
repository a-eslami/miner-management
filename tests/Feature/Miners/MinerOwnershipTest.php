<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirements 4.2, 4.3 and 8.1: a miner belongs to its owner alone (task 13b; design
 * "Traceability table" rows 4.2, 4.3, 8.1, ADR-12, sequence "pool change").
 *
 * Another user's miner, viewed or changed, gets exactly the 404 a missing miner gets (same status,
 * body and content type, HTML and JSON, debug on and off), and its row is left as it was, with no
 * audit entry. The security log entries for these denials are checked in SecurityEventLogTest
 * (NFR-5). Every pool change request of a signed-in user counts against the 5 per minute limit
 * (4.8), so no test here sends more than 5 as one user.
 */
final class MinerOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /** RFC 5737. */
    private const CLIENT_IP = '203.0.113.21';

    private const OWNER_POOL_URL = 'stratum+tcp://pool-1.example.com:3333';

    /** A valid URL, different from the owner's: the owner's own change to it succeeds (control). */
    private const NEW_POOL_URL = 'stratum+ssl://pool-2.example.com:4444';

    private const CHANGED = 'Pool URL changed.';

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');
        $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
    }

    /** @return array<string, array{bool}> */
    public static function formats(): array
    {
        return ['HTML' => [false], 'JSON' => [true]];
    }

    /**
     * View and change, each with debug off and on: the response for another user's miner equals
     * the response for an ID that has no miner. 4 pool change requests by the intruder, under the
     * limit.
     */
    #[DataProvider('formats')]
    #[Group('req-4.2')]
    public function test_4_2_foreign_miner_gets_same_404_as_missing_one(bool $json): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = $this->minerOf($owner);
        $missingId = (int) Miner::query()->max('id') + 1000;
        $this->assertNull(Miner::query()->find($missingId));
        $before = $this->rawMiner($miner);

        $this->actingAs($intruder);
        $bodies = ['view' => [], 'change' => []];

        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);
            $label = 'debug '.($debug ? 'on' : 'off');

            foreach (['view', 'change'] as $action) {
                $missing = $this->send($action, $missingId, $json);
                $foreign = $this->send($action, $miner, $json);

                $this->assertSame(404, $missing->getStatusCode(), "{$action}, missing miner, {$label}");
                $this->assertSame(404, $foreign->getStatusCode(), "{$action}, another user's miner, {$label}");
                $this->assertSame((string) $missing->getContent(), (string) $foreign->getContent(), "{$action}: same body, {$label}");
                $this->assertSame($missing->headers->get('Content-Type'), $foreign->headers->get('Content-Type'), "{$action}: same type, {$label}");

                $bodies[$action][] = (string) $foreign->getContent();
            }
        }

        foreach ($bodies as $action => [$debugOff, $debugOn]) {
            $this->assertSame($debugOff, $debugOn, "{$action}: the same with debug on and off");

            if ($json) {
                $this->assertSame(['message' => 'Not found.'], json_decode($debugOff, true, flags: JSON_THROW_ON_ERROR), $action);
            } else {
                $this->assertStringContainsString('Page not found.', $debugOff, $action);
            }

            // Nothing about the miner leaks.
            foreach (['Owner rig 42', self::OWNER_POOL_URL, 'owner.rig42', '192.0.2.42'] as $detail) {
                $this->assertStringNotContainsString($detail, $debugOff, "{$action}: {$detail}");
            }
        }

        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());

        // Control: the miner page opens for the owner.
        $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk()->assertSeeText('Owner rig 42');
    }

    /**
     * 4 requests by the intruder, each with a valid URL that differs from the current one: an HTML
     * form post, a JSON request, one that also names the intruder as owner, and one that sends the
     * owner's own URL in another case. Each is 404, and nothing about the miner changes.
     */
    #[Group('req-4.3')]
    public function test_4_3_foreign_pool_change_leaves_miner_unchanged(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = $this->minerOf($owner);
        $intrudersMiner = Miner::factory()->for($intruder)->create(['pool_url' => 'stratum+tcp://pool-9.example.com:3333']);
        $before = $this->rawMiner($miner);
        $intrudersBefore = $this->rawMiner($intrudersMiner);

        // Later than the rows' timestamps, so any write to the miner would also move updated_at.
        $this->travel(5)->minutes();

        $this->changePoolUrl($intruder, $miner, self::NEW_POOL_URL)->assertNotFound();
        $this->changePoolUrl($intruder, $miner, self::NEW_POOL_URL, json: true)->assertNotFound();
        $this->changePoolUrl($intruder, $miner, self::NEW_POOL_URL, [
            'user_id' => $intruder->id,
            'name' => 'Taken over',
            'miner_id' => $miner->id,
        ])->assertNotFound();
        $this->changePoolUrl($intruder, $miner, strtoupper(self::OWNER_POOL_URL).'/')->assertNotFound();

        $this->assertSame($before, $this->rawMiner($miner), 'The owner\'s miner is unchanged, column by column.');
        $this->assertSame($intrudersBefore, $this->rawMiner($intrudersMiner), 'The intruder\'s own miner is untouched too.');
        $this->assertSame(0, $this->auditCount(), 'No audit entry.');

        // Control: the owner's own request with the same URL is saved.
        $this->changePoolUrl($owner, $miner, self::NEW_POOL_URL)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame(self::NEW_POOL_URL, $this->rawMiner($miner)['pool_url']);
        $this->assertSame(1, $this->auditCount());
    }

    /**
     * Requirement 8.1, standalone: user B, signed in, tries to change user A's miner. The request
     * is refused (404), A's pool URL is unchanged in the database, and no audit entry is written.
     * Run it alone with `php artisan test --group=req-8.1`.
     */
    #[Group('req-8.1')]
    public function test_8_1_user_cannot_change_another_users_miner(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $minerOfA = Miner::factory()->for($userA)->create(['pool_url' => 'stratum+tcp://pool-a.example.com:3333']);
        $this->assertSame(0, DB::table('pool_change_logs')->count());

        $response = $this->actingAs($userB)
            ->from(route('miners.index'))
            ->patch(route('miners.pool-url.update', $minerOfA), ['pool_url' => 'stratum+tcp://pool-b.example.com:3333']);

        $response->assertNotFound();
        $this->assertAuthenticatedAs($userB);
        $this->assertSame(
            'stratum+tcp://pool-a.example.com:3333',
            DB::table('miners')->where('id', $minerOfA->id)->value('pool_url'),
            'User A\'s pool URL is unchanged.',
        );
        $this->assertSame(0, DB::table('pool_change_logs')->count(), 'No audit entry.');

        // Control: the same request from user A is accepted, so the refusal above was about the owner.
        $this->actingAs($userA)
            ->patch(route('miners.pool-url.update', $minerOfA), ['pool_url' => 'stratum+tcp://pool-b.example.com:3333'])
            ->assertRedirect(route('miners.show', $minerOfA));
        $this->assertSame('stratum+tcp://pool-b.example.com:3333', DB::table('miners')->where('id', $minerOfA->id)->value('pool_url'));
        $this->assertSame(1, DB::table('pool_change_logs')->count());
    }

    private function minerOf(User $owner): Miner
    {
        return Miner::factory()->for($owner)->create([
            'name' => 'Owner rig 42',
            'ip_address' => '192.0.2.42',
            'pool_url' => self::OWNER_POOL_URL,
            'worker_name' => 'owner.rig42',
        ]);
    }

    /** View (GET miners.show) or change (PATCH miners.pool-url.update) as the signed-in user. */
    private function send(string $action, Miner|int $miner, bool $json): TestResponse
    {
        if ($action === 'view') {
            return $json ? $this->getJson(route('miners.show', $miner)) : $this->get(route('miners.show', $miner));
        }

        $data = ['pool_url' => self::NEW_POOL_URL];

        return $json
            ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
            : $this->from(route('miners.index'))->patch(route('miners.pool-url.update', $miner), $data);
    }

    /**
     * PATCH miners.pool-url.update as $user, from the miner page, as its form does.
     *
     * @param  array<string, mixed>  $extra  other fields sent along
     */
    private function changePoolUrl(User $user, Miner $miner, mixed $poolUrl, array $extra = [], bool $json = false): TestResponse
    {
        $this->actingAs($user)->from(route('miners.show', $miner));
        $data = ['pool_url' => $poolUrl] + $extra;

        return $json
            ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
            : $this->patch(route('miners.pool-url.update', $miner), $data);
    }

    /** @return array<string, mixed> the miner's row as stored */
    private function rawMiner(Miner $miner): array
    {
        return (array) DB::table('miners')->where('id', $miner->id)->first();
    }

    private function auditCount(): int
    {
        return DB::table('pool_change_logs')->count();
    }
}
