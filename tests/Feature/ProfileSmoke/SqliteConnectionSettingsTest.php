<?php

namespace Tests\Feature\ProfileSmoke;

use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 10, follow-up from task 9: the sqlite connection waits for a busy database (busy_timeout)
 * and starts every transaction with BEGIN IMMEDIATE (transaction_mode), so concurrent writes such
 * as two pool changes or two uploads wait for each other instead of failing with SQLITE_BUSY.
 */
final class SqliteConnectionSettingsTest extends TestCase
{
    #[Group('req-6.2')]
    public function test_6_2_the_sqlite_connection_sets_a_busy_timeout_and_immediate_transactions(): void
    {
        $this->assertSame(5000, config('database.connections.sqlite.busy_timeout'));
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));

        // Applied to the live connection (Illuminate\Database\Connectors\SQLiteConnector).
        $this->assertSame(5000, (int) array_values((array) DB::selectOne('pragma busy_timeout'))[0]);
    }

    /**
     * BEGIN IMMEDIATE takes the write lock when the transaction starts, before its first write: a
     * second writer cannot start its own immediate transaction meanwhile. (With DEFERRED, the
     * Laravel default, it could, and the two would collide at their first writes.)
     */
    #[Group('req-6.2')]
    public function test_6_2_a_transaction_holds_the_write_lock_from_its_start(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'minertest-sqlite-');
        $this->assertIsString($path);

        config(['database.connections.minertest_file' => ['database' => $path] + config('database.connections.sqlite')]);
        $connection = DB::connection('minertest_file');
        $connection->statement('create table t (id integer primary key)');

        $other = new PDO('sqlite:'.$path);
        $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $other->setAttribute(PDO::ATTR_TIMEOUT, 0);   // fail at once instead of waiting

        try {
            $connection->beginTransaction();   // nothing written yet

            try {
                $other->exec('BEGIN IMMEDIATE');
                $other->exec('ROLLBACK');
                $this->fail('A second writer could start while the first transaction was open.');
            } catch (PDOException $e) {
                $this->assertStringContainsString('database is locked', $e->getMessage());
            }

            $connection->rollBack();

            // Once the first transaction ends, the second writer gets the lock.
            $other->exec('BEGIN IMMEDIATE');
            $other->exec('ROLLBACK');
        } finally {
            $other = null;
            DB::purge('minertest_file');

            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
