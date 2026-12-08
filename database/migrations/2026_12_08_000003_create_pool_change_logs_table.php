<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The pool change audit log (design "Data model" > pool_change_logs; Requirement 6, ADR-9, ADR-10,
 * threat TH20).
 *
 * - Append-only. The PoolChangeLog model throws on updating and deleting, and on SQLite three
 *   triggers refuse every UPDATE and DELETE, including query-builder and raw SQL ones that skip
 *   model events, and every INSERT that reuses an existing id (6.4). The third one is needed
 *   because SQLite's REPLACE conflict resolution (REPLACE INTO, INSERT OR REPLACE) deletes the
 *   old row without firing delete triggers unless recursive_triggers is on, so it would
 *   otherwise overwrite an entry (design "Data model" > pool_change_logs, decided 2026-12-08).
 * - Both foreign keys RESTRICT, so deleting a miner or a user can never cascade into the log.
 * - The old and new pool URLs and the client IP are copied as values (ADR-10).
 * - created_at only, in UTC (the app timezone); there is no updated_at, and no default: every
 *   insert must say when the change happened.
 * - (miner_id, id) serves a miner's history, newest first (6.6, NFR-7); (user_id) serves the
 *   foreign key check when a user is deleted.
 */
return new class extends Migration
{
    /** The message every trigger aborts with; PoolChangeLog uses the same words. */
    private const APPEND_ONLY = 'pool_change_logs is append-only';

    public function up(): void
    {
        Schema::create('pool_change_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('miner_id')->constrained('miners')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('old_pool_url', 255);
            $table->string('new_pool_url', 255);
            $table->string('ip_address', 45);
            $table->timestamp('created_at');

            $table->index(['miner_id', 'id']);
            $table->index('user_id');
        });

        if ($this->isSqlite()) {
            DB::connection($this->getConnection())->unprepared(
                "CREATE TRIGGER pool_change_logs_no_update BEFORE UPDATE ON pool_change_logs\n"
                ."BEGIN SELECT RAISE(ABORT, '".self::APPEND_ONLY."'); END"
            );

            DB::connection($this->getConnection())->unprepared(
                "CREATE TRIGGER pool_change_logs_no_delete BEFORE DELETE ON pool_change_logs\n"
                ."BEGIN SELECT RAISE(ABORT, '".self::APPEND_ONLY."'); END"
            );

            // An insert whose id is already taken can only be a REPLACE (or an upsert): a plain
            // INSERT would fail on the primary key anyway. Inserts without an id are unaffected.
            DB::connection($this->getConnection())->unprepared(
                "CREATE TRIGGER pool_change_logs_no_replace BEFORE INSERT ON pool_change_logs\n"
                ."WHEN EXISTS (SELECT 1 FROM pool_change_logs WHERE id = NEW.id)\n"
                ."BEGIN SELECT RAISE(ABORT, '".self::APPEND_ONLY."'); END"
            );
        }
    }

    public function down(): void
    {
        if ($this->isSqlite()) {
            DB::connection($this->getConnection())->unprepared('DROP TRIGGER IF EXISTS pool_change_logs_no_update');
            DB::connection($this->getConnection())->unprepared('DROP TRIGGER IF EXISTS pool_change_logs_no_delete');
            DB::connection($this->getConnection())->unprepared('DROP TRIGGER IF EXISTS pool_change_logs_no_replace');
        }

        Schema::dropIfExists('pool_change_logs');
    }

    /** The triggers use SQLite syntax; the app only runs on SQLite (ADR-15). */
    private function isSqlite(): bool
    {
        return DB::connection($this->getConnection())->getDriverName() === 'sqlite';
    }
};
