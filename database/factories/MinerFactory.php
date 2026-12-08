<?php

namespace Database\Factories;

use App\Models\Miner;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test miners with reserved test data only (design TS0 Determinism, TD10): IPv4 addresses from the
 * documentation ranges of RFC 5737, pool hosts under example.com, and worker names the worker rule
 * accepts. Uses Faker, so it is for tests only: the production image has no Faker, and the seeders
 * do not use factories.
 *
 * @extends Factory<Miner>
 */
class MinerFactory extends Factory
{
    /** RFC 5737 documentation networks (TEST-NET-1, -2 and -3). */
    public const IP_PREFIXES = ['192.0.2.', '198.51.100.', '203.0.113.'];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Rig '.fake()->bothify('??-###'),
            'ip_address' => fake()->randomElement(self::IP_PREFIXES).fake()->numberBetween(1, 254),
            'pool_url' => self::poolUrl(fake()->numberBetween(1, 999), fake()->randomElement(['stratum+tcp', 'stratum+ssl'])),
            'worker_name' => fake()->randomElement(['rig', 'worker', 'asic']).fake()->randomElement(['-', '.', '_']).fake()->numberBetween(1, 999),
        ];
    }

    /** A canonical pool URL on a reserved host: stratum+tcp://pool-<n>.example.com:3333. */
    public static function poolUrl(int $n, string $scheme = 'stratum+tcp', int $port = 3333): string
    {
        return $scheme.'://pool-'.$n.'.example.com:'.$port;
    }
}
