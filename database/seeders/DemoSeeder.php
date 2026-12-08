<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Optional demo data: one account with a few miners, so a reviewer can look around without
 * registering (design "Open questions").
 *
 *   docker compose run --rm app php artisan db:seed --class=DemoSeeder --force
 *
 * The password is random, printed once on the console and never stored anywhere else: the
 * database holds only its Argon2id hash (no committed credentials, NFR-3). Running it again
 * changes nothing and prints no password; "docker compose down -v" resets all data.
 *
 * Reserved test data only: an example.com address, documentation IP addresses (RFC 5737 and
 * RFC 3849) and example.com pool hosts. No fake() and no factories: the production image has no
 * Faker.
 */
final class DemoSeeder extends Seeder
{
    public const EMAIL = 'demo@example.com';

    public const NAME = 'Demo User';

    public const PASSWORD_LENGTH = 20;

    /** @var list<array{name: string, ip_address: string, pool_url: string, worker_name: string}> */
    public const MINERS = [
        ['name' => 'Rack A, rig 1', 'ip_address' => '192.0.2.10', 'pool_url' => 'stratum+tcp://pool-1.example.com:3333', 'worker_name' => 'rack-a.rig1'],
        ['name' => 'Rack A, rig 2', 'ip_address' => '192.0.2.11', 'pool_url' => 'stratum+ssl://pool-2.example.com:443', 'worker_name' => 'rack-a.rig2'],
        ['name' => 'Garage miner', 'ip_address' => '198.51.100.25', 'pool_url' => 'stratum+tcp://eu.pool-3.example.com:4444', 'worker_name' => 'garage_01'],
        ['name' => 'Lab ASIC (IPv6)', 'ip_address' => '2001:db8::25', 'pool_url' => 'stratum+tcp://pool-1.example.com:3333', 'worker_name' => 'lab-asic'],
    ];

    public function run(): void
    {
        if (User::query()->where('email', self::EMAIL)->exists()) {
            $this->command?->warn('The demo account '.self::EMAIL.' already exists. Nothing was changed and no password is shown.');
            $this->command?->line('To start over, delete all data with "docker compose down -v".');

            return;
        }

        $password = Str::password(self::PASSWORD_LENGTH, symbols: false);

        $user = DB::transaction(function () use ($password): User {
            // The "hashed" cast stores an Argon2id hash, never the password itself.
            $user = User::query()->create([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'password' => $password,
            ]);

            foreach (self::MINERS as $miner) {
                $user->miners()->create($miner);
            }

            return $user;
        });

        $miners = $user->miners()->count();

        $this->command?->info('Demo account created with '.$miners.' miners. Sign in with:');
        $this->command?->line('  Email:    '.self::EMAIL);
        $this->command?->line('  Password: '.$password);
        $this->command?->line('The password is shown only this once and is not stored anywhere else.');
    }
}
