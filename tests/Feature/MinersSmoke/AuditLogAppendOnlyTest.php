<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Throwable;

/**
 * Task 8: the pool change log is append-only (6.4, ADR-9, TH20). The model refuses updates and
 * deletes; the SQLite triggers refuse the statements that skip model events, including a REPLACE
 * of an existing entry (task 9); RESTRICT foreign keys stop a miner or user delete from taking
 * entries with it. The traceability tests come in task 13.
 */
final class AuditLogAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    /** The append-only triggers on pool_change_logs, sorted by name. */
    private const TRIGGERS = ['pool_change_logs_no_delete', 'pool_change_logs_no_replace', 'pool_change_logs_no_update'];

    private const TAMPERED_URL = 'stratum+tcp://evil.example.com:3333';

    /**
     * Each attempt must throw, and leave the entry exactly as it was (design TS5 6.4 b).
     *
     * @return array<string, array{Closure(PoolChangeLog): mixed, class-string<Throwable>}>
     */
    public static function attempts(): array
    {
        $tampered = 'stratum+tcp://evil.example.com:3333';

        return [
            'model update()' => [fn (PoolChangeLog $log) => $log->update(['new_pool_url' => $tampered]), LogicException::class],
            'attribute change and save()' => [function (PoolChangeLog $log) use ($tampered) {
                $log->new_pool_url = $tampered;

                return $log->save();
            }, LogicException::class],
            'model delete()' => [fn (PoolChangeLog $log) => $log->delete(), LogicException::class],
            'Eloquent query update' => [fn (PoolChangeLog $log) => PoolChangeLog::query()->whereKey($log->id)->update(['new_pool_url' => $tampered]), QueryException::class],
            'Eloquent query delete' => [fn (PoolChangeLog $log) => PoolChangeLog::query()->whereKey($log->id)->delete(), QueryException::class],
            'query builder update' => [fn () => DB::table('pool_change_logs')->update(['ip_address' => '198.51.100.66']), QueryException::class],
            'query builder delete' => [fn () => DB::table('pool_change_logs')->delete(), QueryException::class],
            'query builder truncate' => [fn () => DB::table('pool_change_logs')->truncate(), QueryException::class],
            'query builder upsert of an existing ID' => [fn (PoolChangeLog $log) => DB::table('pool_change_logs')->upsert(
                [['id' => $log->id, 'miner_id' => $log->miner_id, 'user_id' => $log->user_id, 'old_pool_url' => $log->old_pool_url, 'new_pool_url' => $tampered, 'ip_address' => $log->ip_address, 'created_at' => '2026-12-07 10:00:00']],
                ['id'],
                ['new_pool_url'],
            ), QueryException::class],
            'raw SQL update' => [fn () => DB::update("update pool_change_logs set created_at = '2000-01-01 00:00:00'"), QueryException::class],
            'raw SQL delete' => [fn () => DB::delete('delete from pool_change_logs'), QueryException::class],
            // SQLite's REPLACE deletes the old row without firing delete triggers (recursive
            // triggers are off), so only pool_change_logs_no_replace stops these two.
            'raw SQL REPLACE INTO of an existing ID' => [fn (PoolChangeLog $log) => self::rawInsert('REPLACE', self::tamperedCopy($log)), QueryException::class],
            'raw SQL INSERT OR REPLACE of an existing ID' => [fn (PoolChangeLog $log) => self::rawInsert('INSERT OR REPLACE', self::tamperedCopy($log)), QueryException::class],
        ];
    }

    /**
     * @param  Closure(PoolChangeLog): mixed  $attempt
     * @param  class-string<Throwable>  $expected
     */
    #[DataProvider('attempts')]
    #[Group('req-6.4')]
    public function test_6_4_an_audit_entry_cannot_be_changed_or_deleted(Closure $attempt, string $expected): void
    {
        $log = PoolChangeLog::factory()->create(['created_at' => '2026-12-07 10:15:30']);
        $before = (array) DB::table('pool_change_logs')->where('id', $log->id)->first();

        try {
            $attempt($log);
            $this->fail('The attempt did not throw.');
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e);
            $this->assertStringContainsString(PoolChangeLog::APPEND_ONLY, $e->getMessage());
        }

        $this->assertSame(1, DB::table('pool_change_logs')->count());
        $this->assertSame($before, (array) DB::table('pool_change_logs')->where('id', $log->id)->first(), 'The entry is unchanged.');
    }

    #[Group('req-6.4')]
    public function test_6_4_entries_can_still_be_added(): void
    {
        $miner = Miner::factory()->create();

        DB::table('pool_change_logs')->insert([
            'miner_id' => $miner->id,
            'user_id' => $miner->user_id,
            'old_pool_url' => 'stratum+tcp://pool-1.example.com:3333',
            'new_pool_url' => 'stratum+tcp://pool-2.example.com:3333',
            'ip_address' => '203.0.113.7',
            'created_at' => '2026-12-07 10:15:30',
        ]);
        PoolChangeLog::factory()->forMiner($miner)->create();

        $this->assertSame(2, PoolChangeLog::query()->where('miner_id', $miner->id)->count());

        // created_at has no default: an insert must say when the change happened.
        $this->assertThrows(fn () => DB::table('pool_change_logs')->insert([
            'miner_id' => $miner->id,
            'user_id' => $miner->user_id,
            'old_pool_url' => 'stratum+tcp://pool-1.example.com:3333',
            'new_pool_url' => 'stratum+tcp://pool-2.example.com:3333',
            'ip_address' => '203.0.113.7',
        ]), QueryException::class);
    }

    /**
     * Task 9: a raw REPLACE of an existing entry aborts and leaves it unchanged, while REPLACE and
     * INSERT OR REPLACE of a new ID, and inserts without an ID, still add entries. The control at
     * the end drops the trigger and shows that the REPLACE would otherwise overwrite the entry.
     */
    #[Group('req-6.4')]
    public function test_6_4_replace_of_an_existing_entry_aborts_and_new_entries_can_still_be_added(): void
    {
        $log = PoolChangeLog::factory()->create(['created_at' => '2026-12-07 10:15:30']);
        $before = (array) DB::table('pool_change_logs')->where('id', $log->id)->first();

        foreach (['REPLACE', 'INSERT OR REPLACE'] as $verb) {
            $this->assertThrows(
                fn () => self::rawInsert($verb, self::tamperedCopy($log)),
                QueryException::class,
                PoolChangeLog::APPEND_ONLY,
            );
            $this->assertSame($before, (array) DB::table('pool_change_logs')->where('id', $log->id)->first(), $verb.': the entry is unchanged.');
        }

        // New IDs are not refused: neither REPLACE with a free ID nor an insert without an ID.
        $this->assertTrue(self::rawInsert('REPLACE', ['id' => $log->id + 1] + self::tamperedCopy($log)));
        $this->assertTrue(self::rawInsert('INSERT OR REPLACE', ['id' => $log->id + 2] + self::tamperedCopy($log)));
        $this->assertTrue(DB::table('pool_change_logs')->insert(array_diff_key(self::tamperedCopy($log), ['id' => true])));
        $this->assertSame(4, DB::table('pool_change_logs')->count());
        $this->assertSame($before, (array) DB::table('pool_change_logs')->where('id', $log->id)->first());

        // Control: without the trigger, the REPLACE silently overwrites the entry (the delete
        // trigger does not fire), so the trigger is what refuses it. RefreshDatabase rolls the
        // DROP back.
        DB::unprepared('DROP TRIGGER pool_change_logs_no_replace');
        self::rawInsert('REPLACE', self::tamperedCopy($log));
        $this->assertSame(self::TAMPERED_URL, DB::table('pool_change_logs')->where('id', $log->id)->value('new_pool_url'));
    }

    /**
     * Gate 3 S-L3 (migration 2026_12_08_000004): SQLite gives NEW.id the value -1 in a BEFORE
     * INSERT trigger when the id is not set, so a raw row with id -1 used to make every later audit
     * insert, and so every pool change, fail. Now a pool change still writes its entry, and a
     * REPLACE of an existing entry still aborts.
     */
    #[Group('req-6.4')]
    #[Group('req-6.1')]
    public function test_6_4_a_row_with_id_minus_one_does_not_block_pool_changes(): void
    {
        $miner = Miner::factory()->create(['pool_url' => 'stratum+tcp://pool-1.example.com:3333']);
        $owner = User::query()->findOrFail($miner->user_id);
        $log = PoolChangeLog::factory()->forMiner($miner)->create(['created_at' => '2026-12-07 10:15:30']);

        $this->assertTrue(self::rawInsert('INSERT', ['id' => -1] + self::tamperedCopy($log)));

        $this->actingAs($owner)
            ->from(route('miners.show', $miner))
            ->patch(route('miners.pool-url.update', $miner), ['pool_url' => 'stratum+tcp://pool-2.example.com:3333'])
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasNoErrors();

        $this->assertSame('stratum+tcp://pool-2.example.com:3333', DB::table('miners')->where('id', $miner->id)->value('pool_url'));
        $this->assertSame(1, DB::table('pool_change_logs')->where('id', '>', $log->id)->where('new_pool_url', 'stratum+tcp://pool-2.example.com:3333')->count(), 'The change wrote its entry.');

        // A REPLACE of an existing (positive) entry still aborts and leaves it unchanged.
        $before = (array) DB::table('pool_change_logs')->where('id', $log->id)->first();
        $this->assertThrows(fn () => self::rawInsert('REPLACE', self::tamperedCopy($log)), QueryException::class, PoolChangeLog::APPEND_ONLY);
        $this->assertSame($before, (array) DB::table('pool_change_logs')->where('id', $log->id)->first());
    }

    #[Group('req-6.4')]
    public function test_6_4_foreign_keys_are_enforced_and_restrict_deleting_miners_and_users(): void
    {
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys, 'SQLite foreign keys are on.');

        $log = PoolChangeLog::factory()->create();
        $miner = Miner::query()->findOrFail($log->miner_id);
        $owner = User::query()->findOrFail($miner->user_id);

        $this->assertThrows(fn () => DB::table('miners')->where('id', $miner->id)->delete(), QueryException::class, 'FOREIGN KEY constraint failed');
        $this->assertThrows(fn () => DB::table('users')->where('id', $owner->id)->delete(), QueryException::class, 'FOREIGN KEY constraint failed');
        $this->assertThrows(fn () => Miner::factory()->create(['user_id' => $owner->id + 1000]), QueryException::class, 'FOREIGN KEY constraint failed');

        $this->assertTrue(DB::table('miners')->where('id', $miner->id)->exists());
        $this->assertTrue(DB::table('users')->where('id', $owner->id)->exists());

        $actions = collect(Schema::getForeignKeys('pool_change_logs'))->mapWithKeys(
            fn (array $key): array => [$key['columns'][0] => strtolower((string) $key['on_delete'])],
        )->all();
        $this->assertSame(['miner_id' => 'restrict', 'user_id' => 'restrict'], collect($actions)->sortKeys()->all());

        $minerKeys = Schema::getForeignKeys('miners');
        $this->assertCount(1, $minerKeys);
        $this->assertSame(['user_id', 'users', 'restrict'], [$minerKeys[0]['columns'][0], $minerKeys[0]['foreign_table'], strtolower((string) $minerKeys[0]['on_delete'])]);
    }

    #[Group('req-6.4')]
    #[Group('req-nfr7')]
    public function test_6_4_nfr7_schema_has_the_columns_indexes_and_triggers_of_the_design(): void
    {
        $this->assertSame(
            ['id', 'user_id', 'name', 'ip_address', 'pool_url', 'worker_name', 'created_at', 'updated_at'],
            Schema::getColumnListing('miners'),
        );
        $this->assertSame(
            ['id', 'miner_id', 'user_id', 'old_pool_url', 'new_pool_url', 'ip_address', 'created_at'],
            Schema::getColumnListing('pool_change_logs'),
        );

        $this->assertContains(['user_id', 'id'], $this->indexColumns('miners'));
        $this->assertContains(['miner_id', 'id'], $this->indexColumns('pool_change_logs'));
        $this->assertContains(['user_id'], $this->indexColumns('pool_change_logs'));

        $this->assertSame(self::TRIGGERS, $this->triggers(DB::connection()->getName()));
    }

    #[Group('req-6.4')]
    public function test_6_4_rolling_back_the_migrations_drops_the_triggers(): void
    {
        // A second, empty in-memory database, so the test database is not touched.
        config(['database.connections.migration_check' => ['database' => ':memory:'] + config('database.connections.sqlite')]);

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'migration_check', '--force' => true]));
        $this->assertSame(self::TRIGGERS, $this->triggers('migration_check'));

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'migration_check', '--force' => true]));
        $this->assertSame([], $this->triggers('migration_check'));
        $this->assertFalse(Schema::connection('migration_check')->hasTable('pool_change_logs'));
        $this->assertFalse(Schema::connection('migration_check')->hasTable('miners'));

        DB::purge('migration_check');
    }

    /**
     * The entry's own row with another new pool URL: what a REPLACE that tampers with it would write.
     *
     * @return array<string, mixed>
     */
    private static function tamperedCopy(PoolChangeLog $log): array
    {
        return [
            'id' => $log->id,
            'miner_id' => $log->miner_id,
            'user_id' => $log->user_id,
            'old_pool_url' => $log->old_pool_url,
            'new_pool_url' => self::TAMPERED_URL,
            'ip_address' => $log->ip_address,
            'created_at' => '2026-12-07 10:00:00',
        ];
    }

    /**
     * A raw "<verb> INTO pool_change_logs" statement, as SQL that skips Eloquent and the query
     * builder would send it.
     *
     * @param  'INSERT'|'REPLACE'|'INSERT OR REPLACE'  $verb
     * @param  array<string, mixed>  $row
     */
    private static function rawInsert(string $verb, array $row): bool
    {
        $columns = array_keys($row);

        return DB::insert(
            $verb.' INTO pool_change_logs ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')',
            array_values($row),
        );
    }

    /** @return list<list<string>> */
    private function indexColumns(string $table): array
    {
        return array_map(static fn (array $index): array => $index['columns'], Schema::getIndexes($table));
    }

    /** @return list<string> the trigger names on pool_change_logs, sorted */
    private function triggers(string $connection): array
    {
        return DB::connection($connection)
            ->table('sqlite_master')
            ->where('type', 'trigger')
            ->where('tbl_name', 'pool_change_logs')
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }
}
