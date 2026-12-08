<?php

namespace Tests\Feature\PoolChangeSmoke;

use App\Exceptions\PoolUrlChangedConcurrently;
use App\Models\Miner;
use App\Models\User;
use Database\Factories\MinerFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 9: the pool change and its audit entry are saved together or not at all (6.2, design TS5),
 * and a change made by another request between the read and the update is neither overwritten nor
 * recorded (TH20). Failures are injected at the database layer with SQLite triggers, so they hold
 * whatever the Action uses to write. RefreshDatabase runs each test in a transaction, so the
 * Action's own transaction is a savepoint, and the injected triggers are rolled back afterwards.
 */
final class PoolChangeAtomicityTest extends TestCase
{
    use InteractsWithPoolChanges;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->travelTo(Carbon::parse('2026-12-07 10:15:30', 'UTC'));
    }

    /** @return array<string, array{string}> */
    public static function injectedFailures(): array
    {
        return [
            'the audit insert fails' => ["CREATE TRIGGER t_fail BEFORE INSERT ON pool_change_logs BEGIN SELECT RAISE(ABORT, 'injected'); END"],
            'the miner update fails' => ["CREATE TRIGGER t_fail BEFORE UPDATE OF pool_url ON miners BEGIN SELECT RAISE(ABORT, 'injected'); END"],
        ];
    }

    #[DataProvider('injectedFailures')]
    #[Group('req-6.2')]
    #[Group('req-10.2')]
    public function test_6_2_when_either_write_fails_neither_is_saved(string $trigger): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $before = $this->rawMiner($miner);

        DB::unprepared($trigger);
        // A minute later, so a miner update that slipped through would also move updated_at.
        $this->travel(1)->minutes();

        $response = $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2))
            ->assertStatus(500)
            ->assertSeeText('Something went wrong.');
        foreach (['injected', 'SQLSTATE', 'pool_change_logs', MinerFactory::poolUrl(2)] as $detail) {
            $this->assertStringNotContainsString($detail, (string) $response->getContent());
        }

        $this->assertSame($before, $this->rawMiner($miner), 'The miner is unchanged.');
        $this->assertSame(0, $this->auditCount(), 'No audit entry.');
        $this->assertSame(1, DB::transactionLevel(), 'The Action\'s transaction was rolled back and closed.');

        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2), json: true)
            ->assertStatus(500)
            ->assertExactJson(['message' => 'Server Error']);
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());

        // Control: without the injected failure the same request saves both.
        DB::unprepared('DROP TRIGGER t_fail');
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2))
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', 'Pool URL changed.');
        $this->assertSame(MinerFactory::poolUrl(2), $this->rawPoolUrl($miner));
        $this->assertSame(1, $this->auditCount());
    }

    /**
     * Another request changes the pool URL right after this one read it. The conditional update
     * then matches no row: nothing is written and the user gets a field error, not a 500. The
     * simulated change runs inside the Action's transaction on the same connection, so the
     * rollback undoes it too; the test checks that the submitted value was not saved.
     */
    #[Group('req-6.1')]
    #[Group('req-6.2')]
    #[Group('req-6.3')]
    public function test_6_1_a_change_made_after_the_read_is_not_overwritten_and_the_user_is_told(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $submitted = MinerFactory::poolUrl(2);

        $fired = 0;
        DB::listen(function (QueryExecuted $query) use (&$fired, $miner): void {
            // The Action's read of the current value; route-model binding selects "*" instead.
            if ($fired > 0 || ! str_starts_with($query->sql, 'select "pool_url" from "miners"')) {
                return;
            }

            $fired++;
            DB::table('miners')->where('id', $miner->id)->update(['pool_url' => MinerFactory::poolUrl(3)]);
        });

        // The error is read from the page the user is sent back to. (Asserting on the session
        // first would restart the JSON-serialised store, and the next request's restart would
        // then drop the error bag: see Tests\TestCase::flashedErrors().)
        $this->changePoolUrl($owner, $miner, $submitted)->assertRedirect(route('miners.show', $miner));

        $this->assertSame(1, $fired, 'The other change ran between the read and the update.');
        $this->assertNotSame($submitted, $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());

        $document = $this->document($this->get(route('miners.show', $miner))->assertOk());
        $this->assertSame(PoolUrlChangedConcurrently::MESSAGE, trim(str_replace('Error:', '', (string) $document->querySelector('#pool_url-error')?->textContent)));
        $this->assertNotNull($document->querySelector('#error-summary a[href="#pool_url"]'));
        $this->assertNull($document->querySelector('[role="status"]'), 'No success message.');

        // A JSON request gets the same field error as a 422.
        $fired = 0;
        $this->changePoolUrl($owner, $miner, $submitted, json: true)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pool_url' => PoolUrlChangedConcurrently::MESSAGE]);
        $this->assertSame(1, $fired);
        $this->assertNotSame($submitted, $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());
    }
}
