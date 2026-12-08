<?php

namespace Database\Factories;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test audit entries with reserved test data only (design TS0 Determinism): canonical pool URLs on
 * example.com hosts and client IPs from the RFC 5737 documentation ranges. The actor is the miner's
 * owner unless a test sets user_id itself. For tests only (Faker); in the app, entries are written
 * by the pool change Action (task 9).
 *
 * @extends Factory<PoolChangeLog>
 */
class PoolChangeLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $from = fake()->numberBetween(1, 499);

        return [
            'miner_id' => Miner::factory(),
            'user_id' => static fn (array $attributes): int => (int) Miner::query()->whereKey($attributes['miner_id'])->value('user_id'),
            'old_pool_url' => MinerFactory::poolUrl($from),
            'new_pool_url' => MinerFactory::poolUrl($from + 1),
            'ip_address' => fake()->randomElement(MinerFactory::IP_PREFIXES).fake()->numberBetween(1, 254),
            'created_at' => now(),
        ];
    }

    /** An entry for this miner, made by its owner. */
    public function forMiner(Miner $miner): static
    {
        return $this->state(fn (): array => [
            'miner_id' => $miner->id,
            'user_id' => $miner->user_id,
        ]);
    }
}
