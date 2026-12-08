<?php

namespace Database\Seeders;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The NFR-7 data set: one user with 100 miners and 100 pool change log entries per miner (10,000
 * entries), for the performance test (task 13) and for a manual look at the stack.
 *
 *   docker compose run --rm app php artisan db:seed --class=PerformanceSeeder --force
 *
 * Without arguments it creates the account performance@example.com with a random password, printed
 * once and stored only as its hash, and seeds it; if that account already exists it changes
 * nothing. A test can seed an existing user instead: $seeder->__invoke(['userId' => $user->id]).
 *
 * Rows are inserted with the query builder in chunks (design TS6 NFR-7: factories would be too
 * slow), inside one transaction, with explicit values only: no fake() and no factories, because the
 * production image has no Faker. The query builder skips the Miner pool_url mutator, so every URL
 * here is already canonical. Entry IDs grow with their time, like real entries, so "newest first"
 * by ID is also newest first by time.
 */
final class PerformanceSeeder extends Seeder
{
    public const EMAIL = 'performance@example.com';

    public const NAME = 'Performance Test User';

    public const MINERS = 100;

    public const LOGS_PER_MINER = 100;

    /** Rows per INSERT; 6 bound values each, well under SQLite's variable limit. */
    public const CHUNK = 1000;

    public function run(?int $userId = null): void
    {
        $password = null;

        if ($userId === null) {
            if (User::query()->where('email', self::EMAIL)->exists()) {
                $this->command?->warn('The account '.self::EMAIL.' already exists. Nothing was changed and no password is shown.');
                $this->command?->line('To start over, delete all data with "docker compose down -v".');

                return;
            }

            $password = Str::password(20, symbols: false);
        }

        $started = hrtime(true);

        $userId = DB::transaction(function () use ($userId, $password): int {
            if ($password !== null) {
                // The "hashed" cast stores an Argon2id hash, never the password itself.
                $userId = User::query()->create(['name' => self::NAME, 'email' => self::EMAIL, 'password' => $password])->id;
            }

            $this->seedMinersAndHistory((int) $userId);

            return (int) $userId;
        });

        $seconds = (hrtime(true) - $started) / 1e9;
        $miners = DB::table('miners')->where('user_id', $userId)->count();
        $entries = DB::table('pool_change_logs')->where('user_id', $userId)->count();

        $this->command?->info(sprintf(
            'Performance data for user %d: %d miners and %d pool change log entries (%.1f s).',
            $userId,
            $miners,
            $entries,
            $seconds,
        ));

        if ($password !== null) {
            $this->command?->line('Sign in with:');
            $this->command?->line('  Email:    '.self::EMAIL);
            $this->command?->line('  Password: '.$password);
            $this->command?->line('The password is shown only this once and is not stored anywhere else.');
        }
    }

    /** The canonical pool URL a seeded miner has after its $round-th change (0 = as added). */
    public static function poolUrl(int $round): string
    {
        return 'stratum+tcp://pool-'.$round.'.example.com:3333';
    }

    private function seedMinersAndHistory(int $userId): void
    {
        // Miners are added first, one minute apart, then changed in rounds: in each round every
        // miner's pool URL changes once, one minute after the previous change. The last change
        // is one minute ago.
        $minutes = self::MINERS + self::MINERS * self::LOGS_PER_MINER;
        $start = CarbonImmutable::now('UTC')->startOfMinute()->subMinutes($minutes);

        $minerIds = [];

        for ($m = 1; $m <= self::MINERS; $m++) {
            $addedAt = $start->addMinutes($m - 1)->format('Y-m-d H:i:s');

            $minerIds[$m] = (int) DB::table('miners')->insertGetId([
                'user_id' => $userId,
                'name' => sprintf('Performance miner %03d', $m),
                'ip_address' => '192.0.2.'.$m,
                'pool_url' => self::poolUrl(self::LOGS_PER_MINER),
                'worker_name' => sprintf('perf-%03d', $m),
                'created_at' => $addedAt,
                'updated_at' => $addedAt,
            ]);
        }

        $rows = [];
        $minute = self::MINERS;

        for ($round = 1; $round <= self::LOGS_PER_MINER; $round++) {
            foreach ($minerIds as $minerId) {
                $rows[] = [
                    'miner_id' => $minerId,
                    'user_id' => $userId,
                    'old_pool_url' => self::poolUrl($round - 1),
                    'new_pool_url' => self::poolUrl($round),
                    'ip_address' => '198.51.100.'.(($round % 254) + 1),
                    'created_at' => $start->addMinutes($minute++)->format('Y-m-d H:i:s'),
                ];

                if (count($rows) === self::CHUNK) {
                    DB::table('pool_change_logs')->insert($rows);
                    $rows = [];
                }
            }
        }

        if ($rows !== []) {
            DB::table('pool_change_logs')->insert($rows);
        }
    }
}
