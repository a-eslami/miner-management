<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate 3 S-L3: pool_change_logs_no_replace must not block ordinary inserts (6.1, 6.4).
 *
 * In a BEFORE INSERT trigger, SQLite gives NEW.id the value -1 when the insert does not set the
 * id (it is assigned later). The original trigger asked "does a row with id NEW.id exist?", so a
 * single row with id -1, written by raw SQL, made every later pool change fail its audit insert,
 * and so the change itself. The trigger now looks only at ids above 0: the ids SQLite assigns, and
 * the only ones a REPLACE of a real entry can name. A REPLACE of an existing entry still aborts.
 *
 * SQLite only, like the original triggers (ADR-15). down() restores the original trigger.
 */
return new class extends Migration
{
    /** The message every trigger aborts with; PoolChangeLog uses the same words. */
    private const APPEND_ONLY = 'pool_change_logs is append-only';

    public function up(): void
    {
        $this->replaceTrigger('WHEN NEW.id > 0 AND EXISTS (SELECT 1 FROM pool_change_logs WHERE id = NEW.id)');
    }

    public function down(): void
    {
        $this->replaceTrigger('WHEN EXISTS (SELECT 1 FROM pool_change_logs WHERE id = NEW.id)');
    }

    private function replaceTrigger(string $when): void
    {
        $connection = DB::connection($this->getConnection());

        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $connection->unprepared('DROP TRIGGER IF EXISTS pool_change_logs_no_replace');
        $connection->unprepared(
            "CREATE TRIGGER pool_change_logs_no_replace BEFORE INSERT ON pool_change_logs\n"
            .$when."\n"
            ."BEGIN SELECT RAISE(ABORT, '".self::APPEND_ONLY."'); END"
        );
    }
};
