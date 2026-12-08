<?php

namespace Tests\Feature\Privacy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * NFR-4a: the app stores only the personal data listed in product.md (task 15; design TS6 NFR-4a,
 * "Privacy review" data inventory, ADR-15, traceability row NFR-4a data).
 *
 * product.md "Key constraints" lists: name, email, password hash, 2FA secret and recovery codes,
 * profile picture, miner IP addresses, worker names, IP addresses in the audit log and in security
 * log entries, and rate-limiter keys (in the cache table, about one minute). The reviewed
 * allow-lists below map every column of the tables that hold user data to that list; anything
 * else is a non-personal key, a timestamp or configuration. A new table or column fails here until
 * it is reviewed.
 *
 * Laravel's skeleton `sessions` table (IP address, user agent) and `password_reset_tokens` table
 * (email, bearer token) exist but are never written: sessions are files (ADR-15) and there is no
 * password reset (10.8). The second test runs a whole journey on the runtime session driver and
 * checks that they stay empty.
 */
final class DataInventoryTest extends TestCase
{
    use PrivacyJourney;
    use RefreshDatabase;

    /** Every table in the schema (SQLite internals excluded by Laravel). */
    private const TABLES = [
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations',
        'miners', 'password_reset_tokens', 'pool_change_logs', 'sessions', 'users',
    ];

    private const COLUMNS = [
        'users' => [
            'id',
            'name',                       // listed: name
            'email',                      // listed: email
            'email_verified_at',          // unused (no verification feature), always null
            'password',                   // listed: password hash
            'two_factor_secret',          // listed: 2FA secret (encrypted)
            'two_factor_recovery_codes',  // listed: recovery codes (encrypted)
            'two_factor_confirmed_at',
            'remember_token',             // session mechanism, not personal data about the user
            'profile_picture_path',       // listed: profile picture (a random file name on a private disk)
            'created_at',
            'updated_at',
        ],
        'miners' => [
            'id',
            'user_id',
            'name',                       // miner name (configuration)
            'ip_address',                 // listed: miner IP address
            'pool_url',                   // configuration
            'worker_name',                // listed: worker name
            'created_at',
            'updated_at',
        ],
        'pool_change_logs' => [
            'id',
            'miner_id',
            'user_id',
            'old_pool_url',
            'new_pool_url',
            'ip_address',                 // listed: IP address in the audit log
            'created_at',
        ],
    ];

    #[Group('req-nfr4')]
    #[Group('req-nfr4a')]
    public function test_nfr4_tables_hold_only_listed_personal_data(): void
    {
        $this->assertEqualsCanonicalizing(
            self::TABLES,
            Schema::getTableListing(schemaQualified: false),
            'Every table is in the reviewed inventory.',
        );

        foreach (self::COLUMNS as $table => $columns) {
            $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing($table), "The {$table} columns match the reviewed allow-list.");
        }

        // The rate-limiter keys live in the cache table, which holds only key, value and expiry.
        $this->assertEqualsCanonicalizing(['key', 'value', 'expiration'], Schema::getColumnListing('cache'));
    }

    #[Group('req-nfr4')]
    #[Group('req-nfr4a')]
    public function test_nfr4_session_and_reset_tables_stay_empty_after_full_journey(): void
    {
        $this->setUpPrivacyJourney();

        $journey = $this->runPrivacyJourney();

        // Control: the journey ran on the runtime driver and its sessions are files.
        $this->assertSame('file', config('session.driver'));
        $files = array_values(array_filter(
            (array) scandir($this->journeySessionDirectory),
            fn (mixed $file): bool => is_string($file) && is_file($this->journeySessionDirectory.'/'.$file),
        ));
        $this->assertNotEmpty($files, 'Session state was written to files.');
        $this->assertTrue($journey['user']->hasEnabledTwoFactorAuthentication());
        $this->assertNotNull($journey['user']->profile_picture_path, 'The picture upload completed.');

        // No session row holds an IP address or user agent, and no reset token was ever stored.
        $this->assertSame(0, DB::table('sessions')->count(), 'The sessions table is never written.');
        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'The password_reset_tokens table is never written.');

        // The one account holds no data beyond the list: the unused verification column stays empty.
        $this->assertSame(1, DB::table('users')->count());
        $this->assertNull(DB::table('users')->value('email_verified_at'));
    }
}
